<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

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
        if (! $outbox || $outbox->status === 'sent') {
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
        $platformOnly = false;
        if ($held && ! $user && $organisation) {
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
        $subject = $held ? "$appName: campaign sending on hold" : ($outbox->event === 'started'
            ? "$appName: campaign processing started"
            : "$appName: campaign processing complete");

        if ($held) {
            $reason = $organisation->sendgrid_health_hold_reason ?: 'The SendGrid health hold may have been cleared since this alert.';
            $body = $platformOnly
                ? "SendGrid placed sending for {$organisation->name} on hold. $reason\n\nReview the company health settings: ".url("/platform/companies/{$organisation->id}")
                : "Sending for \"{$campaign->name}\" was placed on hold. $reason\n\nReview the campaign for its current status and next steps: ".url("/organisations/{$campaign->organisation_id}/campaigns/{$campaign->id}");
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
            Mail::raw($body, function ($message) use ($user, $subject, $held) {
                $address = $held && $user->is_platform_admin ? ($user->queue_hold_alert_email ?: $user->email) : $user->email;
                $message->to($address)->subject($subject);
            });
        } catch (\Throwable $exception) {
            DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
                'status' => 'queued',
                'last_error' => class_basename($exception),
                'updated_at' => now(),
            ]);

            throw $exception;
        }

        DB::table('campaign_notification_outbox')->where('id', $this->outboxId)->update([
            'status' => 'sent',
            'sent_at' => now(),
            'last_error' => null,
            'updated_at' => now(),
        ]);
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
