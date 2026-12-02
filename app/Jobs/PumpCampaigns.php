<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\BiEligibilityService;
use App\Services\CampaignService;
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
        $remainingBudget = max(10, min(1000, (int) config('dispatch.campaign_queue.max_jobs_per_tick', 250)));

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
            ->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($campaigns as $campaign) {
            if ($remainingBudget <= 0) {
                break;
            }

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
                \App\Models\AuditLog::record('campaign.processing', $fresh->organisation_id, ['campaign_id' => $fresh->id]);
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

            $provider = $campaign->snapshot['provider'] ?? 'simulation';
            $dispatchLimit = max(1, min(1000, (int) config('dispatch.campaign_queue.dispatch_batch_size', 100)));
            if (in_array($provider, ['sendgrid', 'smtp'], true)) {
                $dispatchLimit = min($dispatchLimit, max(1, (int) config("dispatch.$provider.per_minute", 30)));
            }
            $dispatchLimit = min($dispatchLimit, $remainingBudget);

            $rows = DB::transaction(function () use ($campaign, $dispatchLimit) {
                $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'processing') {
                    return collect();
                }

                $reservationExpiredBefore = now()->subMinutes(max(1, (int) config('dispatch.campaign_queue.reservation_minutes', 10)));
                $query = $locked->recipients()
                    ->whereIn('status', ['pending', 'deferred'])
                    ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('queue_reserved_at')->orWhere('queue_reserved_at', '<=', $reservationExpiredBefore));
                if ($locked->bi_list_id) {
                    $query->whereNotNull('bi_contact_id')
                        ->where('bi_approval_status', 'approved')
                        ->where('bi_approval_expires_at', '>', now());
                }

                $rows = $query->orderBy('id')->limit($dispatchLimit)->lockForUpdate()->get(['id']);
                if ($rows->isNotEmpty()) {
                    $locked->recipients()->whereIn('id', $rows->pluck('id'))->update(['queue_reserved_at' => now()]);
                }

                return $rows;
            });
            foreach ($rows as $recipient) {
                DeliverRecipient::dispatch($recipient->id);
            }
            $remainingBudget -= $rows->count();

            app(CampaignService::class)->complete($campaign->id);
        }
    }
}
