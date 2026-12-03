<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\BiListImport;
use App\Models\CampaignRecipient;
use App\Services\BiEligibilityService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshBiCampaignEligibility implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 120;

    public function __construct(public int $importId) {}

    public function backoff(): array
    {
        return [15, 60, 180, 300];
    }

    public function handle(BiEligibilityService $eligibility): void
    {
        $import = BiListImport::find($this->importId);
        if (! $import || $import->status !== 'completed' || $import->eligibility_status === 'complete') {
            return;
        }
        $rows = CampaignRecipient::where('campaign_id', $import->campaign_id)
            ->whereNotNull('bi_contact_id')->whereIn('status', ['pending', 'deferred'])
            ->where(function ($q) {
                $q->whereIn('bi_approval_status', ['unknown', 'retry'])->orWhere(fn ($expired) => $expired->where('bi_approval_status', 'approved')->where('bi_approval_expires_at', '<=', now()));
            })
            ->orderBy('id')->limit(100)->get();
        if ($rows->isEmpty()) {
            $import->update(['eligibility_status' => 'complete', 'error_code' => null]);

            return;
        }
        $eligibility->refreshBatch($rows);
        self::dispatch($import->id)->afterCommit();
    }

    public function failed(?\Throwable $e): void
    {
        BiListImport::whereKey($this->importId)->update(['eligibility_status' => 'failed', 'error_code' => $e instanceof BiApiException ? $e->safeCode : 'eligibility_check_failed']);
    }
}
