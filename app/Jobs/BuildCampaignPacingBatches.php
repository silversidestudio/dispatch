<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Services\InAppNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class BuildCampaignPacingBatches implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 90;

    public function __construct(public int $campaignId) {}

    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(): void
    {
        $complete = DB::transaction(function () {
            $campaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $campaign || $campaign->status !== 'scheduled' || $campaign->pacing_assignment_status !== 'building') {
                return true;
            }

            $batchSize = max(1, min(max(Campaign::PACING_BATCH_SIZES), (int) $campaign->pacing_batch_size));
            $rows = $campaign->recipients()
                ->where('id', '>', (int) $campaign->pacing_assignment_cursor)
                ->orderBy('id')->limit(1000)->get(['id']);

            if ($rows->isNotEmpty()) {
                $offset = (int) $campaign->pacing_assignment_processed;
                $groups = [];
                foreach ($rows as $index => $row) {
                    $batch = intdiv($offset + $index, $batchSize) + 1;
                    $groups[$batch][] = $row->id;
                }
                foreach ($groups as $batch => $ids) {
                    $campaign->recipients()->whereIn('id', $ids)->update(['pacing_batch' => $batch]);
                }
                $campaign->pacing_assignment_cursor = (int) $rows->last()->id;
                $campaign->pacing_assignment_processed = $offset + $rows->count();
            }

            $isComplete = $rows->count() < 1000;
            $campaign->pacing_assignment_status = $isComplete ? 'complete' : 'building';
            $campaign->save();

            if ($isComplete) {
                $pacing = $campaign->snapshot['pacing'] ?? [];
                $deliveryMode = $campaign->snapshot['delivery_mode'] ?? 'sendgrid_live';
                AuditLog::record('campaign.pacing_batches_prepared', $campaign->organisation_id, [
                    'campaign_id' => $campaign->id,
                    'batch_size' => $batchSize,
                    'delivery_mode' => $deliveryMode,
                    'interval_hours' => $pacing['interval_hours'] ?? null,
                    'interval_minutes' => $pacing['interval_minutes'] ?? null,
                    'recipient_count' => $campaign->pacing_assignment_processed,
                ]);
            }

            return $isComplete;
        }, 3);

        if (! $complete) {
            self::dispatch($this->campaignId)->afterCommit();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $campaign = DB::transaction(function () use ($exception) {
            $campaign = Campaign::whereKey($this->campaignId)->lockForUpdate()->first();
            if (! $campaign || $campaign->pacing_assignment_status !== 'building') {
                return null;
            }
            $campaign->update([
                'pacing_assignment_status' => 'failed',
                'status' => 'failed',
                'recipient_snapshot_error' => 'The live sending schedule could not be prepared. No recipients were released. Review or duplicate this campaign before trying again.',
            ]);
            AuditLog::record('campaign.pacing_batch_preparation_failed', $campaign->organisation_id, [
                'campaign_id' => $campaign->id,
                'exception' => $exception ? class_basename($exception) : null,
            ]);

            return $campaign->fresh();
        });
        if ($campaign) {
            app(InAppNotificationService::class)->campaignFinished($campaign);
        }
    }
}
