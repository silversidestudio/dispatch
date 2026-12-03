<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\CampaignService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class QueueCampaignRecipients implements ShouldQueue
{
    use Queueable;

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

            $rows = $lockedCampaign->recipients()
                ->whereIn('status', ['pending', 'deferred'])
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('queue_reserved_at')->orWhere('queue_reserved_at', '<=', $reservationExpiredBefore))
                ->orderBy('id')
                ->limit($batchSize)
                ->lockForUpdate()
                ->get(['id']);

            if ($rows->isNotEmpty()) {
                $lockedCampaign->recipients()->whereIn('id', $rows->pluck('id'))->update(['queue_reserved_at' => now()]);
            }

            return $rows->pluck('id');
        }, 3);

        if ($recipientIds->isEmpty()) {
            app(CampaignService::class)->complete($this->campaignId);

            return;
        }

        $connection = (string) config('queue.default');
        $queueName = (string) config("queue.connections.$connection.queue", 'default');
        $jobs = $recipientIds->map(fn ($id) => (new DeliverRecipient((int) $id))->onQueue('default'))->all();
        try {
            Queue::connection($connection)->bulk($jobs, '', $queueName);
        } catch (\Throwable $exception) {
            Campaign::find($this->campaignId)?->recipients()
                ->whereIn('id', $recipientIds)
                ->whereIn('status', ['pending', 'deferred'])
                ->update(['queue_reserved_at' => null]);
            throw $exception;
        }

        Campaign::find($this->campaignId)?->recipients()
            ->whereIn('id', $recipientIds)
            ->whereNull('horizon_enqueued_at')
            ->update(['horizon_enqueued_at' => now()]);

        if ($recipientIds->count() === $batchSize) {
            self::dispatch($this->campaignId)->onQueue('campaign-control');
        }

        app(CampaignService::class)->complete($this->campaignId);
    }

    public function failed(?\Throwable $exception): void
    {
        $campaign = Campaign::find($this->campaignId);
        if ($campaign) {
            AuditLog::record('campaign.queueing_retry_exhausted', $campaign->organisation_id, [
                'campaign_id' => $campaign->id,
                'exception' => $exception ? class_basename($exception) : null,
            ]);
        }
    }
}
