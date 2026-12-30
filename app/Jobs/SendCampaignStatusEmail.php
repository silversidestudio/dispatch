<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\User;
use App\Services\CampaignAlertMailer;
use App\Services\InAppNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class SendCampaignStatusEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 30;

    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function __construct(public int $outboxId) {}

    public function handle(): void
    {
        $outbox = DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->first();
        if (! $outbox || in_array($outbox->status, ['sent', 'logged'], true)) {
            return;
        }

        DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
            'status' => 'sending',
            'attempts' => DB::raw('attempts + 1'),
            'updated_at' => now(),
        ]);

        $campaign = Campaign::where('organisation_id', $outbox->organisation_id)->find($outbox->campaign_id);
        $organisation = Organisation::whereKey($outbox->organisation_id)->where('status', 'active')->first();
        $user = $organisation?->members()->where('users.id', $outbox->user_id)->first();
        $held = str_starts_with($outbox->event, 'held:');
        $resumed = str_starts_with($outbox->event, 'resumed:');
        $cleared = str_starts_with($outbox->event, 'cleared:');
        $platformOnly = false;
        if (($held || $resumed || $cleared) && ! $user && $organisation) {
            $user = User::whereKey($outbox->user_id)->where('is_platform_admin', true)->where('status', 'active')->first();
            $platformOnly = (bool) $user;
        }
        if (! $campaign || ! $user || ! $user->email_verified_at || $user->status !== 'active') {
            DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
                'status' => 'skipped',
                'last_error' => 'recipient_unavailable',
                'updated_at' => now(),
            ]);

            return;
        }

        $appName = config('app.name');
        $mode = $campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode ?? 'simulation';
        $simulation = $mode === 'simulation';
        $provider = ($campaign->snapshot['provider'] ?? 'sendgrid') === 'smtp' ? 'SMTP relay' : 'SendGrid';
        $subject = $held ? "$appName: campaign sending on hold" : ($cleared ? "$appName: SendGrid health hold cleared" : ($resumed ? "$appName: campaign resumed" : ($outbox->event === 'started'
            ? "$appName: campaign processing started"
            : "$appName: campaign processing complete")));

        if ($held) {
            $reason = $organisation->sendgrid_health_hold_reason ?: 'The SendGrid health hold may have been cleared since this alert.';
            $body = $platformOnly
                ? "SendGrid placed sending for {$organisation->name} on hold. $reason\n\nReview the company health settings: ".url("/platform/companies/{$organisation->id}")
                : "Sending for \"{$campaign->name}\" was placed on hold. $reason\n\nReview the campaign for its current status and next steps: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}");
        } elseif ($cleared) {
            $body = $platformOnly
                ? "The SendGrid health hold for {$organisation->name} was cleared. Paused campaigns may still need to be resumed.\n\nReview the company settings: ".url("/platform/companies/{$organisation->id}")
                : "The SendGrid health hold for \"{$campaign->name}\" was cleared. A paused campaign may still need to be resumed.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}");
            if (! empty($outbox->review_note)) {
                $body = "Administrator review note:\n".trim($outbox->review_note)."\n\n".$body;
            }
        } elseif ($resumed) {
            $body = $platformOnly
                ? "A campaign for {$organisation->name} was resumed. Sending remains subject to health checks.\n\nReview the company settings: ".url("/platform/companies/{$organisation->id}")
                : "Campaign \"{$campaign->name}\" was resumed. Sending remains subject to health checks.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}");
        } elseif ($outbox->event === 'started') {
            $body = $simulation
                ? "The simulation for \"{$campaign->name}\" has started. It is processing in the background; no email is being sent.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}")
                : "Sending for \"{$campaign->name}\" has started. Messages are being submitted to {$provider} in controlled batches.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}");
        } else {
            $accepted = $campaign->recipients()->whereIn('status', ['accepted', 'sandbox_validated'])->count();
            $failed = $campaign->recipients()->where('status', 'failed')->count();
            $body = $campaign->status === 'failed'
                ? "Campaign preparation or processing for \"{$campaign->name}\" stopped. {$campaign->recipient_snapshot_error} Review the campaign before trying again.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}")
                : ($simulation
                ? "The simulation for \"{$campaign->name}\" has finished. {$accepted} simulated acceptances and {$failed} failures were recorded. No email was sent.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}")
                : "Sending for \"{$campaign->name}\" has finished. {$accepted} messages were accepted by {$provider}; {$failed} submissions failed. Provider delivery feedback may continue to arrive after sending finishes.\n\nView campaign: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}"));
        }

        try {
            $address = ($held || $resumed || $cleared) && $user->is_platform_admin ? ($user->queue_hold_alert_email ?: $user->email) : $user->email;
            app(CampaignAlertMailer::class)->send($organisation, $address, $subject, $body);
        } catch (\Throwable $exception) {
            DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
                'status' => 'queued',
                'last_error' => class_basename($exception),
                'updated_at' => now(),
            ]);

            throw $exception;
        }

        $logged = in_array(config('mail.default'), ['log', 'array'], true);
        DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
            'status' => $logged ? 'logged' : 'sent',
            'sent_at' => $logged ? null : now(),
            'last_error' => null,
            'updated_at' => now(),
        ]);
        app(InAppNotificationService::class)->emailHandedToMailer($campaign, $user, $this->outboxId, $platformOnly, $logged);
    }

    public function failed(?\Throwable $exception): void
    {
        DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->where('status', 'queued')->update([
            'status' => 'pending',
            'last_error' => $exception ? class_basename($exception) : 'NotificationDeliveryFailed',
            'updated_at' => now(),
        ]);
    }
}
