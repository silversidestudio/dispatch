<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Services\AudienceService;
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
                ->query($campaign->organisation_id, $audience['type'], (int) $audience['id'], true, $audience['rules'] ?? null)
                ->where('contacts.id', '>', $cursor)
                ->where('contacts.id', '<=', $maxId)
                ->orderBy('contacts.id')
                ->limit($chunkSize)
                ->get(['contacts.id', 'contacts.email', 'contacts.first_name', 'contacts.last_name']);

            $timestamp = now();
            $recipientRows = $contacts->map(fn ($contact) => [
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

            $isComplete = $contacts->count() < $chunkSize;
            $campaign->recipient_snapshot_status = $isComplete ? 'complete' : 'building';
            $campaign->recipient_snapshot_started_at = now();
            if ($isComplete) {
                $campaign->recipient_snapshot_finished_at = now();
            }
            $campaign->save();

            if ($isComplete) {
                AuditLog::record('campaign.recipient_snapshot_completed', $campaign->organisation_id, [
                    'campaign_id' => $campaign->id,
                    'recipient_count' => $campaign->recipients()->count(),
                ]);
            }

            return ['complete' => $isComplete, 'recipient_count' => $campaign->recipients()->count()];
        });

        if ($result === null) {
            return;
        }

        if ($result['complete']) {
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
