<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Organisation;
use App\Models\BiListImport;
use App\Exceptions\BiApiException;
use App\Services\BiEligibilityService;
use App\Services\CampaignService;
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
        Campaign::whereIn('status', ['scheduled', 'processing'])->where('scheduled_at', '<=', now())->whereIn('organisation_id', Organisation::where('status', 'active')->select('id'))->orderBy('id')->chunkById(50, function ($campaigns) {
            foreach ($campaigns as $campaign) {
                $ready = DB::transaction(function () use ($campaign) {
                    $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                    if (! in_array($c->status, ['scheduled', 'processing'])) {
                        return false;
                    }$c->update(['status' => 'processing']);
                    return true;
                });
                if (! $ready) continue;
                if ($campaign->bi_list_id) {
                    try {
                        app(BiEligibilityService::class)->refreshPendingBatch($campaign->id, 100);
                    } catch (BiApiException $e) {
                        BiListImport::where('campaign_id', $campaign->id)->where('bi_list_id', $campaign->bi_list_id)->update(['eligibility_status' => 'retrying', 'error_code' => $e->safeCode]);
                        continue;
                    }
                }
                $query = Campaign::findOrFail($campaign->id)->recipients()->whereIn('status', ['pending', 'deferred'])->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
                if ($campaign->bi_list_id) {
                    $query->whereNotNull('bi_contact_id')->where('bi_approval_status', 'approved')->where('bi_approval_expires_at', '>', now());
                }
                $query->select('id')->chunkById(200, function ($rows) {
                    foreach ($rows as $r) DeliverRecipient::dispatch($r->id);
                });
                app(CampaignService::class)->complete($campaign->id);
            }
        });
    }
}
