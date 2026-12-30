<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\CampaignService;
use App\Services\CampaignQueueSummaryService;
use App\Services\SendGridWarmupGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class QueueCampaignRecipients implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 90;

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function __construct(public int $campaignId) {}

    public function handle(): void
    {
        $campaign = Campaign::find($this->campaignId);
        if (! $campaign || $campaign->status !== 'processing' || $campaign->recipient_snapshot_status !== 'complete') {
            return;
        }

        $batchSize = max(1, min(5000, (int) config('dispatch.campaign_queue.enqueue_batch_size', 1000)));
        $reservationExpiredBefore = now()->subMinutes(max(1, (int) config('dispatch.campaign_queue.reservation_minutes', 10)));

        $recipientIds = DB::transaction(function () use ($batchSize, $reservationExpiredBefore) {
            $lockedCampaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $lockedCampaign || $lockedCampaign->status !== 'processing' || $lockedCampaign->recipient_snapshot_status !== 'complete') {
                return collect();
            }

            if (Organisation::whereKey($lockedCampaign->organisation_id)->value('status') !== 'active') {
                return collect();
            }

            $deliveryMode = $lockedCampaign->snapshot['delivery_mode'] ?? 'simulation';
            $pacing = $lockedCampaign->snapshot['pacing'] ?? [];
            $pacingSize = in_array($deliveryMode, ['sendgrid_live', 'smtp_live'], true)
                || ($deliveryMode === 'simulation' && (int) ($pacing['interval_minutes'] ?? 0) > 0)
                ? (int) ($pacing['batch_size'] ?? 0)
                : 0;
            $autoGrowth = $deliveryMode === 'sendgrid_live' && (bool) ($pacing['auto_growth'] ?? false);
            if ($pacingSize > 0 && $lockedCampaign->pacing_next_batch_at) {
                if ($lockedCampaign->pacing_next_batch_at->isFuture()) {
                    return collect();
                }
                $lockedCampaign->update([
                    'pacing_current_batch' => $autoGrowth
                        ? (int) $lockedCampaign->pacing_batch_end + 1
                        : (int) $lockedCampaign->pacing_current_batch + 1,
                    'pacing_batch_end' => null,
                    'pacing_next_batch_at' => null,
                ]);
                $lockedCampaign->refresh();
            }

            $firstBatch = (int) $lockedCampaign->pacing_current_batch;
            if ($autoGrowth && $lockedCampaign->pacing_batch_end === null) {
                $organisation = Organisation::find($lockedCampaign->organisation_id);
                if (! $organisation || ! app(SendGridWarmupGuard::class)->configured($organisation)) {
                    return collect();
                }

                // Snapshot groups contain 50 recipients. Combine groups at each release
                // using the current stage, while the submission guard enforces the daily budget.
                $limit = min(max(Campaign::PACING_BATCH_SIZES), app(SendGridWarmupGuard::class)->dailyLimit($organisation));
                $units = max(1, intdiv($limit, 50));
                $lockedCampaign->update(['pacing_batch_end' => $firstBatch + $units - 1]);
            }
            $lastBatch = $autoGrowth ? (int) $lockedCampaign->pacing_batch_end : $firstBatch;

            app(CampaignQueueSummaryService::class)->register($lockedCampaign, $firstBatch, $lastBatch);

            $query = $lockedCampaign->recipients()
                ->whereIn('status', ['pending', 'deferred'])
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('queue_reserved_at')->orWhere('queue_reserved_at', '<=', $reservationExpiredBefore));

            if ($pacingSize > 0) {
                $query->whereBetween('pacing_batch', [$firstBatch, $lastBatch]);
            }

            if ($lockedCampaign->bi_list_id) {
                $query->whereNotNull('bi_contact_id')
                    ->where('bi_approval_status', 'approved')
                    ->where('bi_approval_expires_at', '>', now());
            }

            $rows = $query->orderBy('id')->limit($batchSize)->lockForUpdate()->get(['id']);
            if ($rows->isNotEmpty()) {
                $lockedCampaign->recipients()->whereIn('id', $rows->pluck('id'))->update(['queue_reserved_at' => now()]);
            } elseif ($pacingSize > 0) {
                $unfinished = $lockedCampaign->recipients()
                    ->whereBetween('pacing_batch', [$firstBatch, $lastBatch])
                    ->whereIn('status', ['pending', 'deferred', 'submitting', 'uncertain'])
                    ->exists();
                $hasNextBatch = $lockedCampaign->recipients()
                    ->where('pacing_batch', '>', $lastBatch)
                    ->exists();
                if (! $unfinished && $hasNextBatch && ! $lockedCampaign->pacing_next_batch_at) {
                    $lastSubmission = DB::table('delivery_attempts')
                        ->join('campaign_recipients', 'campaign_recipients.id', '=', 'delivery_attempts.campaign_recipient_id')
                        ->where('campaign_recipients.campaign_id', $lockedCampaign->id)
                        ->whereBetween('campaign_recipients.pacing_batch', [$firstBatch, $lastBatch])
                        ->whereNotNull('delivery_attempts.finished_at')
                        ->max('delivery_attempts.finished_at');
                    if ($deliveryMode === 'simulation') {
                        $intervalMinutes = max(1, min(1440, (int) ($pacing['interval_minutes'] ?? 0)));
                        $nextBatchAt = $lastSubmission ? Carbon::parse($lastSubmission)->addMinutes($intervalMinutes) : now()->addMinutes($intervalMinutes);
                    } else {
                        $intervalHours = max(1, min(168, (int) ($pacing['interval_hours'] ?? config('dispatch.campaign_queue.pacing_interval_hours', 7))));
                        $nextBatchAt = $lastSubmission ? Carbon::parse($lastSubmission)->addHours($intervalHours) : now()->addHours($intervalHours);
                    }
                    $lockedCampaign->update(['pacing_next_batch_at' => $nextBatchAt]);
                }
            }

            return $rows->pluck('id');
        }, 3);

        if ($recipientIds->isEmpty()) {
            app(CampaignService::class)->complete($this->campaignId);

            return;
        }

        $queueConnection = (string) config('queue.default');
        $queueName = (string) config("queue.connections.$queueConnection.queue", 'default');
        $jobs = $recipientIds->map(fn ($id) => new DeliverRecipient((int) $id))->all();
        try {
            Queue::connection($queueConnection)->bulk($jobs, '', $queueName);
        } catch (\Throwable $exception) {
            // A failed queue write must not strand recipients behind a reservation.
            // If a Redis pipeline partially succeeded, recipient status/locking makes
            // duplicate jobs safe; successful jobs will claim the row first.
            $campaign = Campaign::find($this->campaignId);
            $campaign?->recipients()
                ->whereIn('id', $recipientIds)
                ->whereIn('status', ['pending', 'deferred'])
                ->update(['queue_reserved_at' => null]);

            throw $exception;
        }

        // Record a cumulative, per-recipient handoff marker. It is intentionally
        // distinct from queue_reserved_at, which represents work still in flight.
        $campaign = Campaign::find($this->campaignId);
        $campaign?->recipients()
            ->whereIn('id', $recipientIds)
            ->whereNull('horizon_enqueued_at')
            ->update(['horizon_enqueued_at' => now()]);

        // Continue filling Horizon immediately in another bounded chunk. The recipient
        // workers enforce SendGrid/SMTP rate limits; this producer never calls providers.
        if ($recipientIds->count() === $batchSize) {
            self::dispatch($this->campaignId)->onQueue('campaign-control');
        }

        app(CampaignService::class)->complete($this->campaignId);
    }

    public function failed(?\Throwable $exception): void
    {
        $campaign = DB::transaction(function () use ($exception) {
            $campaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $campaign) {
                return null;
            }

            AuditLog::record('campaign.queueing_retry_exhausted', $campaign->organisation_id, [
                'campaign_id' => $campaign->id,
                'exception' => $exception ? class_basename($exception) : null,
            ]);

            return $campaign->fresh();
        });
    }
}
