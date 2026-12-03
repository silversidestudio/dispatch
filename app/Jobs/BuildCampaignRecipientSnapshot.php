<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Organisation;
use App\Models\Suppression;
use App\Services\AudienceService;
use App\Services\CampaignService;
use App\Services\InAppNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class BuildCampaignRecipientSnapshot implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public int $campaignId) {}

    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(): void
    {
        $campaign = Campaign::find($this->campaignId);
        if (! $campaign || $campaign->status !== 'scheduled' || $campaign->recipient_snapshot_status !== 'building') {
            return;
        }

        $result = DB::transaction(function () {
            $campaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $campaign || $campaign->status !== 'scheduled' || $campaign->recipient_snapshot_status !== 'building') {
                return null;
            }

            $organisationActive = Organisation::whereKey($campaign->organisation_id)->value('status') === 'active';
            if (! $organisationActive) {
                return null;
            }

            $audience = $campaign->snapshot['audience'] ?? null;
            if (! $audience) {
                $campaign->update([
                    'status' => 'failed',
                    'recipient_snapshot_status' => 'failed',
                    'recipient_snapshot_error' => 'The campaign audience could not be prepared. Review the campaign and try again.',
                    'recipient_snapshot_finished_at' => now(),
                ]);

                return ['failed' => true];
            }

            $chunkSize = max(1, min(1000, (int) config('dispatch.campaign_queue.snapshot_batch_size', 250)));
            $cursor = (int) ($campaign->recipient_snapshot_cursor ?? 0);
            $maxId = (int) ($campaign->recipient_snapshot_max_contact_id ?? 0);
            $contacts = app(AudienceService::class)
                ->query($campaign->organisation_id, $audience['type'], (int) $audience['id'])
                ->where('contacts.id', '>', $cursor)
                ->where('contacts.id', '<=', $maxId)
                ->orderBy('contacts.id')
                ->limit($chunkSize)
                ->get(['contacts.id', 'contacts.email']);

            $eligibleContacts = $contacts->isEmpty()
                ? collect()
                : app(AudienceService::class)
                    ->query($campaign->organisation_id, $audience['type'], (int) $audience['id'], true)
                    ->whereIn('contacts.id', $contacts->pluck('id'))
                    ->orderBy('contacts.id')
                    ->get(['contacts.id', 'contacts.email', 'contacts.first_name', 'contacts.last_name']);

            $timestamp = now();
            $eligibleEmails = $eligibleContacts->pluck('email')->map(fn ($email) => strtolower(trim($email)))->all();
            $snapshotSuppressed = $contacts->isEmpty() ? 0 : Suppression::where('organisation_id', $campaign->organisation_id)
                ->whereIn('email', $contacts->pluck('email')->map(fn ($email) => strtolower(trim($email)))
                    ->reject(fn ($email) => in_array($email, $eligibleEmails, true)))
                ->count();

            $rows = $eligibleContacts->map(fn ($contact) => [
                'organisation_id' => $campaign->organisation_id,
                'campaign_id' => $campaign->id,
                'contact_id' => $contact->id,
                'email' => $contact->email,
                'personalisation' => json_encode([
                    'first_name' => $contact->first_name ?? '',
                    'last_name' => $contact->last_name ?? '',
                    'email' => $contact->email,
                ], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempt_count' => 0,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->all();

            if ($rows !== []) {
                DB::table('campaign_recipients')->insertOrIgnore($rows);
                $recipients = CampaignRecipient::where('campaign_id', $campaign->id)
                    ->whereIn('contact_id', $contacts->pluck('id'))
                    ->get(['id']);
                $deliveryMode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
                $provider = $campaign->snapshot['provider'] ?? ($deliveryMode === 'sendgrid_live' ? 'sendgrid' : 'simulation');
                $events = $recipients->map(fn ($recipient) => [
                    'organisation_id' => $campaign->organisation_id,
                    'campaign_id' => $campaign->id,
                    'campaign_recipient_id' => $recipient->id,
                    'delivery_attempt_id' => null,
                    'type' => 'queued',
                    'provider' => $provider,
                    'simulated' => $deliveryMode !== 'sendgrid_live',
                    'event_key' => 'queued-'.$recipient->id,
                    'occurred_at' => $timestamp,
                    'provider_message_id' => null,
                    'url' => null,
                    'metadata' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ])->all();

                if ($events !== []) {
                    DB::table('delivery_events')->insertOrIgnore($events);
                }
            }

            if ($contacts->isNotEmpty()) {
                $campaign->recipient_snapshot_cursor = (int) $contacts->last()->id;
            }
            $campaign->recipient_snapshot_processed += $contacts->count();
            $campaign->recipient_snapshot_eligible += $eligibleContacts->count();
            $campaign->audience_count += $contacts->count();
            $campaign->excluded_count += $contacts->count() - $eligibleContacts->count();
            $campaign->snapshot = [
                ...($campaign->snapshot ?? []),
                'eligible_recipient_count' => $campaign->recipient_snapshot_eligible,
                'suppressed_at_snapshot' => (int) ($campaign->snapshot['suppressed_at_snapshot'] ?? 0) + $snapshotSuppressed,
                'other_ineligible_at_snapshot' => (int) ($campaign->snapshot['other_ineligible_at_snapshot'] ?? 0) + ($contacts->count() - $eligibleContacts->count() - $snapshotSuppressed),
            ];

            $overLimit = $campaign->recipient_snapshot_eligible > (int) config('dispatch.max_recipients');
            $complete = $contacts->count() < $chunkSize || $overLimit;
            $campaign->recipient_snapshot_status = $overLimit ? 'failed' : ($complete ? 'complete' : 'building');
            $campaign->recipient_snapshot_started_at = $campaign->recipient_snapshot_started_at ?? $timestamp;
            if ($complete) {
                $campaign->recipient_snapshot_finished_at = $timestamp;
            }
            if ($overLimit) {
                $campaign->recipient_snapshot_error = 'This audience is over the '.number_format((int) config('dispatch.max_recipients')).'-contact campaign limit.';
            }
            $campaign->save();

            if ($complete) {
                AuditLog::record($overLimit ? 'campaign.recipient_snapshot_failed' : 'campaign.recipient_snapshot_completed', $campaign->organisation_id, [
                    'campaign_id' => $campaign->id,
                    'recipient_count' => $campaign->recipient_snapshot_eligible,
                    'audience_count' => $campaign->audience_count,
                    'excluded_count' => $campaign->excluded_count,
                ]);
            }

            return ['complete' => $complete, 'failed' => $overLimit];
        }, 3);

        if ($result === null) {
            return;
        }
        if ($result['failed']) {
            app(InAppNotificationService::class)->campaignFinished($campaign->fresh());

            return;
        }
        if ($result['complete']) {
            $campaign = $campaign->fresh();
            $errors = app(CampaignService::class)->snapshotErrors($campaign);
            if ($errors !== []) {
                DB::transaction(function () use ($campaign, $errors) {
                    $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== 'scheduled' || $locked->recipient_snapshot_status !== 'complete') {
                        return;
                    }
                    $locked->update([
                        'status' => 'failed',
                        'recipient_snapshot_status' => 'failed',
                        'recipient_snapshot_error' => implode(' ', $errors),
                        'recipient_snapshot_finished_at' => now(),
                    ]);
                    $locked->recipients()->whereIn('status', ['pending', 'deferred'])->update(['status' => 'failed', 'queue_reserved_at' => null]);
                    AuditLog::record('campaign.recipient_snapshot_failed', $locked->organisation_id, ['campaign_id' => $locked->id, 'reason' => 'snapshot_preflight_failed']);
                });
                app(InAppNotificationService::class)->campaignFinished($campaign->fresh());

                return;
            }

            if ($campaign->scheduled_at?->isPast()) {
                PumpCampaigns::dispatch();
            }

            return;
        }

        self::dispatch($this->campaignId);
    }

    public function failed(?\Throwable $exception): void
    {
        $campaign = DB::transaction(function () {
            $campaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $campaign || $campaign->status !== 'scheduled' || $campaign->recipient_snapshot_status !== 'building') {
                return null;
            }

            $campaign->update([
                'status' => 'failed',
                'recipient_snapshot_status' => 'failed',
                'recipient_snapshot_error' => 'Campaign preparation stopped after a background processing error. Review the campaign or ask your administrator for help.',
                'recipient_snapshot_finished_at' => now(),
            ]);
            $campaign->recipients()->whereIn('status', ['pending', 'deferred'])->update(['status' => 'failed']);
            AuditLog::record('campaign.recipient_snapshot_failed', $campaign->organisation_id, ['campaign_id' => $campaign->id]);

            return $campaign->fresh();
        });

        if ($campaign) {
            app(InAppNotificationService::class)->campaignFinished($campaign);
        }
    }
}
