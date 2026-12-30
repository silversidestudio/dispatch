<?php

namespace App\Services;

use App\Jobs\SendCampaignStatusEmail;
use App\Models\Campaign;
use App\Models\ContactImport;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class InAppNotificationService
{
    public function campaignStarted(Campaign $campaign): void
    {
        $mode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
        $title = $mode === 'simulation' ? 'Campaign simulation started' : 'Campaign sending started';
        $body = $mode === 'simulation'
            ? 'The simulation is running in the background. No email is being sent.'
            : 'The campaign is being submitted in controlled batches. Provider feedback will continue to update the campaign report.';

        $this->notifyOrganisationUsers(
            organisationId: $campaign->organisation_id,
            userIds: $campaign->snapshot['notification_user_ids'] ?? [$campaign->created_by],
            eventKey: "campaign.processing:{$campaign->id}",
            type: 'campaign',
            title: $title,
            body: $body,
            targetId: $campaign->id,
        );
        $this->queueCampaignEmails($campaign, 'started');
    }

    public function campaignFinished(Campaign $campaign): void
    {
        $campaign->loadMissing('recipients');
        $mode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
        $provider = ($campaign->snapshot['provider'] ?? 'sendgrid') === 'smtp' ? 'SMTP relay' : 'SendGrid';
        $accepted = $campaign->recipients()->whereIn('status', ['accepted', 'sandbox_validated'])->count();
        $failed = $campaign->recipients()->where('status', 'failed')->count();

        if ($campaign->status === 'failed') {
            $title = 'Campaign stopped';
            $body = 'The campaign stopped after an error. Review its activity before taking further action.';
        } elseif ($mode === 'simulation') {
            $title = 'Simulation complete';
            $body = config('app.name').' finished the simulation. '.$accepted." simulated acceptances; $failed failed. No email was sent.";
        } elseif ($mode === 'sendgrid_sandbox') {
            $title = 'SendGrid test complete';
            $body = "SendGrid checked $accepted messages. No email was delivered to recipients.";
        } else {
            $title = 'Campaign sending complete';
            $body = "$accepted messages accepted by the $provider; $failed submissions failed. Delivery feedback may continue to update the results.";
        }

        $this->notifyOrganisationUsers(
            organisationId: $campaign->organisation_id,
            userIds: $campaign->snapshot['notification_user_ids'] ?? [$campaign->created_by],
            eventKey: "campaign.{$campaign->status}:{$campaign->id}",
            type: 'campaign',
            title: $title,
            body: $body,
            targetId: $campaign->id,
        );
        $this->queueCampaignEmails($campaign, 'finished');
    }

    public function campaignHealthHeld(Campaign $campaign, Organisation $organisation): void
    {
        if (! $organisation->sendgrid_health_hold_at) {
            return;
        }

        $event = 'held:'.$organisation->sendgrid_health_hold_at->timestamp;
        $reason = $organisation->sendgrid_health_hold_reason ?: 'SendGrid feedback requires review.';
        $userIds = $this->alertMemberIds($campaign, $organisation);
        $this->notifyOrganisationUsers(
            organisationId: $campaign->organisation_id,
            userIds: $userIds,
            eventKey: "campaign.{$event}:{$campaign->id}",
            type: 'campaign',
            title: 'Campaign sending on hold',
            body: $reason.' Open the campaign to review the hold and next steps.',
            targetId: $campaign->id,
        );
        $this->queueCampaignEmails($campaign, $event, includePlatformAdmins: true, userIds: $userIds);
    }

    public function campaignResumed(Campaign $campaign): void
    {
        $organisation = Organisation::whereKey($campaign->organisation_id)->where('status', 'active')->first();
        if (! $organisation) {
            return;
        }
        $event = 'resumed:'.Str::uuid();
        $userIds = $this->alertMemberIds($campaign, $organisation);
        $this->notifyOrganisationUsers($organisation->id, $userIds, "campaign.{$event}:{$campaign->id}", 'campaign',
            'Campaign resumed', 'The campaign was resumed. Sending remains subject to the usual checks.', $campaign->id);
        $this->queueCampaignEmails($campaign, $event, includePlatformAdmins: true, userIds: $userIds);
    }

    public function healthHoldCleared(Organisation $organisation, int $holdTimestamp, string $reviewNote): void
    {
        $previousRecipients = DB::table('campaign_notification_outbox')->where('organisation_id', $organisation->id)
            ->where('event', 'held:'.$holdTimestamp);
        Campaign::where('organisation_id', $organisation->id)->where('delivery_mode', 'sendgrid_live')
            ->where(fn ($q) => $q->whereIn('status', ['scheduled', 'processing', 'paused'])
                ->orWhereIn('id', (clone $previousRecipients)->select('campaign_id')))->orderBy('id')
            ->chunkById(100, function ($campaigns) use ($organisation, $holdTimestamp, $previousRecipients, $reviewNote) {
                foreach ($campaigns as $campaign) {
                    $event = 'cleared:'.$holdTimestamp;
                    $ids = array_values(array_unique(array_merge($this->alertMemberIds($campaign, $organisation),
                        (clone $previousRecipients)->where('campaign_id', $campaign->id)->pluck('user_id')->all())));
                    $this->notifyOrganisationUsers($organisation->id, $ids, "campaign.{$event}:{$campaign->id}", 'campaign',
                        'SendGrid health hold cleared', 'The health hold was cleared. A paused campaign may still need to be resumed.', $campaign->id);
                    $this->queueCampaignEmails($campaign, $event, includePlatformAdmins: true, userIds: $ids, reviewNote: $reviewNote);
                }
            });
    }

    private function alertMemberIds(Campaign $campaign, Organisation $organisation): array
    {
        $preferences = $organisation->campaign_alert_preferences ?? [];
        $ids = $campaign->snapshot['notification_user_ids'] ?? [$campaign->created_by];
        $ids = array_merge($ids, $preferences['additional_user_ids'] ?? []);
        if ($preferences['notify_owners'] ?? true) {
            $ids = array_merge($ids, $organisation->members()->wherePivot('role', 'owner')->pluck('users.id')->all());
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function emailHandedToMailer(Campaign $campaign, User $user, int $outboxId, bool $platformOnly, bool $logged = false): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }
        DB::table('notifications')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'type' => $platformOnly ? 'platform_campaign' : 'campaign',
            'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'event_key' => "campaign.email-sent:{$outboxId}",
            'data' => json_encode([
                'type' => $platformOnly ? 'platform_campaign' : 'campaign',
                'title' => $logged ? 'Campaign alert email logged' : 'Campaign alert email sent',
                'body' => $logged ? 'The system mailer is in log or test mode. No email was sent.' : ($platformOnly ? 'The system mail service accepted a campaign alert for a company you administer.' : 'The system mail service accepted an alert for '.$campaign->name.'.'),
                'organisation_id' => $campaign->organisation_id, 'target_id' => $campaign->id,
            ], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function summaryEmailHandedToMailer(Campaign $campaign, string $email, int $deliveryId, bool $logged): void
    {
        $ids = User::where('email', $email)->where('status', 'active')->whereNotNull('email_verified_at')->pluck('id')->all();
        $this->notifyOrganisationUsers($campaign->organisation_id, $ids, "campaign.summary-email:{$deliveryId}", 'campaign',
            $logged ? 'Queue summary email logged' : 'Queue summary email sent',
            $logged ? 'The system mailer is in log or test mode. No email was sent.' : 'The system mail service accepted a queue summary for '.$campaign->name.'.', $campaign->id);
    }

    public function dailySummaryEmailHandedToMailer(Organisation $organisation, string $email, int $deliveryId, bool $logged): void
    {
        $ids = User::where('email', $email)->where('status', 'active')->whereNotNull('email_verified_at')->pluck('id')->all();
        $this->notifyOrganisationUsers($organisation->id, $ids, "daily.summary-email:{$deliveryId}", 'organisation',
            $logged ? 'Daily summary email logged' : 'Daily summary email sent',
            $logged ? 'The system mailer is in log or test mode. No email was sent.' : 'The system mail service accepted the daily sending summary.',
            $organisation->id);
    }

    public function importFinished(ContactImport $import): void
    {
        $title = $import->status === 'failed' ? 'Contact import stopped' : 'Contact import complete';
        $body = $import->status === 'failed'
            ? 'The import stopped before all rows were processed. Review the import for details.'
            : "{$import->successful} contacts imported; {$import->rejected} rows rejected. Review the results and error report.";

        $this->notifyOrganisationUsers(
            organisationId: $import->organisation_id,
            userIds: [$import->user_id],
            eventKey: "contact-import.{$import->status}:{$import->id}",
            type: 'contact_import',
            title: $title,
            body: $body,
            targetId: $import->id,
        );
    }

    private function notifyOrganisationUsers(
        int $organisationId,
        array $userIds,
        string $eventKey,
        string $type,
        string $title,
        string $body,
        int $targetId,
    ): void {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        $organisation = Organisation::query()->whereKey($organisationId)->where('status', 'active')->first();
        if (! $organisation) {
            return;
        }

        $members = $organisation->members()->whereIn('users.id', array_filter($userIds))->get(['users.id']);
        foreach ($members as $member) {
            DB::table('notifications')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'type' => $type,
                'notifiable_type' => User::class,
                'notifiable_id' => $member->id,
                'event_key' => $eventKey,
                'data' => json_encode([
                    'type' => $type,
                    'title' => $title,
                    'body' => $body,
                    'organisation_id' => $organisationId,
                    'target_id' => $targetId,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    private function queueCampaignEmails(Campaign $campaign, string $event, bool $includePlatformAdmins = false, ?array $userIds = null, ?string $reviewNote = null): void
    {
        if (! Schema::hasTable('campaign_notification_outbox')) {
            return;
        }

        $organisation = Organisation::query()->whereKey($campaign->organisation_id)->where('status', 'active')->first();
        if (! $organisation) {
            return;
        }

        $userIds = array_values(array_unique(array_filter($userIds ?? $campaign->snapshot['notification_user_ids'] ?? [$campaign->created_by])));
        $members = $organisation->members()->whereIn('users.id', $userIds)->whereNotNull('users.email_verified_at')->get(['users.id']);
        if ($includePlatformAdmins) {
            $members = $members->concat(User::where('is_platform_admin', true)->where('status', 'active')
                ->whereNotNull('email_verified_at')->get(['id']))->unique('id');
        }
        foreach ($members as $member) {
            $inserted = DB::table('campaign_notification_outbox')->insertOrIgnore([
                'campaign_id' => $campaign->id,
                'organisation_id' => $campaign->organisation_id,
                'user_id' => $member->id,
                'event' => $event,
                'review_note' => $reviewNote,
                'status' => 'queued',
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted) {
                SendCampaignStatusEmail::dispatch((int) DB::getPdo()->lastInsertId())->afterCommit();
            }
        }
    }
}
