<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use App\Services\AudienceService;
use App\Services\CampaignService;
use App\Services\InAppNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class BuildCampaignRecipientSnapshot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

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

            $audience = $campaign->snapshot['audience'] ?? null;
            if (! $audience || ($audience['type'] ?? null) === 'bi_list') {
                $campaign->update([
                    'recipient_snapshot_status' => 'complete',
                    'recipient_snapshot_finished_at' => now(),
                ]);

                return ['complete' => true, 'recipient_count' => $campaign->recipients()->count()];
            }

            $chunkSize = max(1, min(1000, (int) config('dispatch.campaign_queue.snapshot_batch_size', 250)));
            $cursor = (int) ($campaign->recipient_snapshot_cursor ?? 0);
            $maxId = (int) ($campaign->recipient_snapshot_max_contact_id ?? 0);
            $contacts = app(AudienceService::class)
                ->query($campaign->organisation_id, $audience['type'], (int) $audience['id'], false, $audience['rules'] ?? null)
                ->where('contacts.id', '>', $cursor)
                ->where('contacts.id', '<=', $maxId)
                ->orderBy('contacts.id')
                ->limit($chunkSize)
                ->get(['contacts.id', 'contacts.email']);

            $eligibleContacts = $contacts->isEmpty()
                ? collect()
                : app(AudienceService::class)
                    ->query($campaign->organisation_id, $audience['type'], (int) $audience['id'], true, $audience['rules'] ?? null)
                    ->whereIn('contacts.id', $contacts->pluck('id'))
                    ->orderBy('contacts.id')
                    ->get(['contacts.id', 'contacts.email', 'contacts.first_name', 'contacts.last_name']);

            $eligibleBeforeSeriesExclusion = $eligibleContacts->count();
            $previouslySubmittedIds = app(\App\Services\CampaignSeriesExclusion::class)
                ->excludedContactIds($campaign, $eligibleContacts->pluck('id')->map(fn ($id) => (int) $id)->all());
            if ($previouslySubmittedIds !== []) {
                $eligibleContacts = $eligibleContacts->reject(fn ($contact) => in_array((int) $contact->id, $previouslySubmittedIds, true))->values();
            }
            $eligibleAfterSeriesExclusion = $eligibleContacts->count();
            $singleWaveOnly = (bool) ($campaign->snapshot['single_wave_only'] ?? false);
            $waveSize = $singleWaveOnly ? max(0, (int) ($campaign->snapshot['pacing']['batch_size'] ?? 0)) : 0;
            $waveRemaining = $waveSize > 0 ? max(0, $waveSize - (int) $campaign->recipient_snapshot_eligible) : null;
            if ($waveRemaining !== null) {
                $eligibleContacts = $eligibleContacts->take($waveRemaining)->values();
            }

            $timestamp = now();
            $eligibleEmails = $eligibleContacts->pluck('email')->map(fn ($email) => strtolower(trim($email)))->all();
            $snapshotSuppressed = $contacts->isEmpty() ? 0 : Suppression::where('organisation_id', $campaign->organisation_id)
                ->whereIn('email', $contacts->pluck('email')->map(fn ($email) => strtolower(trim($email)))
                    ->reject(fn ($email) => in_array(strtolower(trim($email)), $eligibleEmails, true)))
                ->count();
            $deliveryMode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
            $pacing = $campaign->snapshot['pacing'] ?? [];
            $pacingEnabled = in_array($deliveryMode, ['sendgrid_live', 'smtp_live'], true)
                || ($deliveryMode === 'simulation' && (int) ($pacing['interval_minutes'] ?? 0) > 0);
            $pacingSize = $pacingEnabled ? (int) ($pacing['batch_size'] ?? 0) : 0;
            $baseEligibleOffset = (int) $campaign->recipient_snapshot_eligible;
            $recipientRows = $eligibleContacts->values()->map(fn ($contact, $index) => [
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
                'pacing_batch' => $pacingSize > 0 ? intdiv($baseEligibleOffset + $index, $pacingSize) + 1 : 1,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->all();

            if ($recipientRows !== []) {
                DB::table('campaign_recipients')->insertOrIgnore($recipientRows);

                $recipients = CampaignRecipient::where('campaign_id', $campaign->id)
                    ->whereIn('contact_id', $contacts->pluck('id'))
                    ->get(['id']);
                $deliveryMode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
                $provider = $campaign->snapshot['provider'] ?? 'simulation';
                $events = $recipients->map(fn ($recipient) => [
                    'organisation_id' => $campaign->organisation_id,
                    'campaign_id' => $campaign->id,
                    'campaign_recipient_id' => $recipient->id,
                    'delivery_attempt_id' => null,
                    'type' => 'queued',
                    'provider' => $provider,
                    'simulated' => ! in_array($deliveryMode, ['sendgrid_live', 'smtp_live'], true),
                    'event_key' => 'queued-'.$recipient->id,
                    'occurred_at' => $timestamp,
                    'provider_message_id' => null,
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

            $campaign->recipient_snapshot_processed = (int) $campaign->recipient_snapshot_processed + $contacts->count();
            $campaign->recipient_snapshot_eligible = (int) $campaign->recipient_snapshot_eligible + $eligibleContacts->count();
            $campaign->pacing_assignment_processed = (int) $campaign->pacing_assignment_processed + $eligibleContacts->count();
            $campaign->pacing_assignment_cursor = (int) ($contacts->last()->id ?? $campaign->pacing_assignment_cursor);
            $campaign->pacing_assignment_status = 'complete';
            $campaign->audience_count = (int) $campaign->audience_count + $contacts->count();
            $campaign->excluded_count = (int) $campaign->excluded_count + ($contacts->count() - $eligibleAfterSeriesExclusion);
            $overRecipientLimit = $campaign->recipient_snapshot_eligible > app(\App\Services\CampaignRecipientLimit::class)->forCampaign($campaign);
            $waveLimitReached = $waveSize > 0 && $campaign->recipient_snapshot_eligible >= $waveSize;
            $isComplete = $contacts->count() < $chunkSize || $overRecipientLimit || $waveLimitReached;
            $campaign->snapshot = [
                ...($campaign->snapshot ?? []),
                'eligible_recipient_count' => $campaign->recipient_snapshot_eligible,
                'suppressed_at_snapshot' => (int) ($campaign->snapshot['suppressed_at_snapshot'] ?? 0) + $snapshotSuppressed,
                'other_ineligible_at_snapshot' => (int) ($campaign->snapshot['other_ineligible_at_snapshot'] ?? 0) + ($contacts->count() - $eligibleBeforeSeriesExclusion - $snapshotSuppressed),
                'series_excluded_at_snapshot' => (int) ($campaign->snapshot['series_excluded_at_snapshot'] ?? 0) + ($eligibleBeforeSeriesExclusion - $eligibleAfterSeriesExclusion),
                'not_selected_for_later_wave_at_snapshot' => (int) ($campaign->snapshot['not_selected_for_later_wave_at_snapshot'] ?? 0) + ($eligibleAfterSeriesExclusion - $eligibleContacts->count()),
            ];
            $campaign->recipient_snapshot_status = $isComplete ? 'complete' : 'building';
            $campaign->recipient_snapshot_started_at = now();
            if ($isComplete) {
                $campaign->recipient_snapshot_finished_at = now();
            }
            $campaign->save();

            if ($isComplete) {
                AuditLog::record('campaign.recipient_snapshot_completed', $campaign->organisation_id, [
                    'campaign_id' => $campaign->id,
                    'recipient_count' => $campaign->recipient_snapshot_eligible,
                    'audience_count' => $campaign->audience_count,
                    'excluded_count' => $campaign->excluded_count,
                ]);
            }

            return ['complete' => $isComplete, 'recipient_count' => $campaign->recipient_snapshot_eligible];
        });

        if ($result === null) {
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

        self::dispatch($this->campaignId)->afterCommit();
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
