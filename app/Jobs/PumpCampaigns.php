<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Organisation;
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
        $recoveryCutoff = now()->subMinutes(max(5, (int) config('dispatch.campaign_queue.reservation_minutes', 10)));
        Campaign::where('status', 'scheduled')
            ->where('recipient_snapshot_status', 'building')
            ->where('recipient_snapshot_started_at', '<=', $recoveryCutoff)
            ->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))
            ->orderBy('id')->limit(20)->pluck('id')->each(function ($id) use ($recoveryCutoff) {
                $claimed = DB::transaction(function () use ($id, $recoveryCutoff) {
                    $campaign = Campaign::whereKey($id)->lockForUpdate()->first();
                    if (! $campaign || $campaign->status !== 'scheduled' || $campaign->recipient_snapshot_status !== 'building' || $campaign->recipient_snapshot_started_at?->gt($recoveryCutoff)) {
                        return false;
                    }
                    $campaign->update(['recipient_snapshot_started_at' => now()]);

                    return true;
                });
                if ($claimed) {
                    BuildCampaignRecipientSnapshot::dispatch($id);
                }
            });

        Campaign::whereIn('status', ['scheduled', 'processing'])
            ->where('scheduled_at', '<=', now())
            ->where('recipient_snapshot_status', 'complete')
            ->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))
            ->orderBy('id')->limit(50)->get()->each(function ($campaign) {
                $started = DB::transaction(function () use ($campaign) {
                    $locked = Campaign::whereKey($campaign->id)->lockForUpdate()->first();
                    if (! $locked || ! in_array($locked->status, ['scheduled', 'processing'], true) || $locked->recipient_snapshot_status !== 'complete' || $locked->scheduled_at?->isFuture()) {
                        return false;
                    }
                    if ($locked->status === 'scheduled') {
                        $locked->update(['status' => 'processing']);

                        return true;
                    }

                    return false;
                });

                $fresh = $campaign->fresh();
                if ($started) {
                    app(InAppNotificationService::class)->campaignStarted($fresh);
                    AuditLog::record('campaign.processing', $fresh->organisation_id, ['campaign_id' => $fresh->id]);
                }
                QueueCampaignRecipients::dispatch($fresh->id)->onQueue('campaign-control');
            });
    }
}
