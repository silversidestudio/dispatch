<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\AuditLog;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\BiEligibilityService;
use App\Services\InAppNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class PumpCampaigns implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function handle(): void
    {
        $snapshotRecoveryCutoff = now()->subMinutes(max(5, (int) config('dispatch.campaign_queue.reservation_minutes', 10)));
        Campaign::where('status', 'scheduled')
            ->where('recipient_snapshot_status', 'building')
            ->where('recipient_snapshot_started_at', '<=', $snapshotRecoveryCutoff)
            ->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))
            ->orderBy('id')->limit(20)->pluck('id')->each(function ($id) use ($snapshotRecoveryCutoff) {
                $claimed = DB::transaction(function () use ($id, $snapshotRecoveryCutoff) {
                    $campaign = Campaign::whereKey($id)->lockForUpdate()->first();
                    if (! $campaign || $campaign->status !== 'scheduled' || $campaign->recipient_snapshot_status !== 'building' || $campaign->recipient_snapshot_started_at?->gt($snapshotRecoveryCutoff)) {
                        return false;
                    }
                    $campaign->update(['recipient_snapshot_started_at' => now()]);

                    return true;
                });

                if ($claimed) {
                    BuildCampaignRecipientSnapshot::dispatch($id);
                }
            });

        $campaigns = Campaign::whereIn('status', ['scheduled', 'processing'])
            ->where('scheduled_at', '<=', now())
            ->where('recipient_snapshot_status', 'complete')
            ->where('pacing_assignment_status', 'complete')
            ->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($campaigns as $campaign) {
            $state = DB::transaction(function () use ($campaign) {
                $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'scheduled' && $locked->status !== 'processing') {
                    return ['ready' => false, 'started' => false];
                }
                if ($locked->recipient_snapshot_status !== 'complete' || $locked->scheduled_at?->isFuture()) {
                    return ['ready' => false, 'started' => false];
                }

                $started = $locked->status === 'scheduled';
                if ($started) {
                    $locked->update(['status' => 'processing']);
                }

                return ['ready' => true, 'started' => $started];
            });

            if (! $state['ready']) {
                continue;
            }

            if ($state['started']) {
                $fresh = $campaign->fresh();
                app(InAppNotificationService::class)->campaignStarted($fresh);
                AuditLog::record('campaign.processing', $fresh->organisation_id, ['campaign_id' => $fresh->id]);
            }

            if ($campaign->bi_list_id) {
                try {
                    app(BiEligibilityService::class)->refreshPendingBatch($campaign->id, 100);
                } catch (BiApiException $e) {
                    BiListImport::where('campaign_id', $campaign->id)
                        ->where('bi_list_id', $campaign->bi_list_id)
                        ->update(['eligibility_status' => 'retrying', 'error_code' => $e->safeCode]);

                    continue;
                }
            }

            // Fill Horizon independently of the provider's sending rate. Each recipient
            // job applies the provider limit immediately before making an external request.
            QueueCampaignRecipients::dispatch($campaign->id)->onQueue('campaign-control');
        }
    }
}
