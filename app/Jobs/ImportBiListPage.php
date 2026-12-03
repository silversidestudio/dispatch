<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use App\Services\BiIntegrationAccess;
use App\Services\BiListService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ImportBiListPage implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 90;

    public function __construct(public int $importId) {}

    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(BiListService $lists): void
    {
        $import = BiListImport::find($this->importId);
        if (! $import || $import->status === 'completed') {
            return;
        }
        app(BiIntegrationAccess::class)->assertAllowed($import->organisation_id);
        $expectedCursor = $import->cursor;
        $page = $lists->snapshotPage($import->organisation_id, $import->bi_list_id, $expectedCursor);
        DB::transaction(function () use ($import, $page, $expectedCursor) {
            $locked = BiListImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                return;
            }
            abort_unless($locked->cursor === $expectedCursor, 409, 'The import cursor advanced in another worker.');
            $campaign = Campaign::where('organisation_id', $locked->organisation_id)->whereKey($locked->campaign_id)->lockForUpdate()->firstOrFail();
            abort_unless($campaign->status === 'draft' && ! $campaign->snapshot, 422, 'Only a draft campaign can receive an imported BI audience.');
            $new = 0;
            $duplicates = 0;
            foreach ($page['data'] as $row) {
                $email = (string) $row['email'];
                $existing = CampaignRecipient::where('campaign_id', $campaign->id)->where('bi_contact_id', (string) $row['contact_id'])->first();
                if ($existing) {
                    if ($existing->email !== $email) {
                        $existing->update(['status' => 'suppressed', 'bi_approval_status' => 'address_changed']);
                    }

                    continue;
                }
                if (CampaignRecipient::where('campaign_id', $campaign->id)->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->exists()) {
                    $duplicates++;

                    continue;
                }
                $suppressed = Suppression::where('organisation_id', $campaign->organisation_id)->where('email', strtolower(trim($email)))->exists();
                CampaignRecipient::create([
                    'organisation_id' => $campaign->organisation_id,
                    'campaign_id' => $campaign->id,
                    'contact_id' => null,
                    'email' => $email,
                    'personalisation' => ['first_name' => (string) ($row['first_name'] ?? ''), 'last_name' => (string) ($row['last_name'] ?? ''), 'email' => $email],
                    'status' => $suppressed ? 'suppressed' : 'pending',
                    'bi_contact_id' => (string) $row['contact_id'],
                    'bi_business_id' => isset($row['business_id']) ? substr((string) $row['business_id'], 0, 191) : null,
                    'bi_list_id' => $locked->bi_list_id,
                    'bi_approval_status' => $suppressed ? 'locally_suppressed' : 'unknown',
                    'bi_imported_at' => now(),
                ]);
                $new++;
            }
            $locked->imported_count += $new;
            $locked->duplicate_count += $duplicates;
            $locked->page_count++;
            $locked->cursor = $page['next_cursor'];
            $locked->started_at ??= now();
            $locked->status = $page['next_cursor'] === null ? 'completed' : 'processing';
            $locked->eligibility_status = $page['next_cursor'] === null ? 'checking' : 'pending';
            $locked->completed_at = $page['next_cursor'] === null ? now() : null;
            $locked->error_code = null;
            $locked->save();
            $campaign->update(['bi_list_id' => $locked->bi_list_id, 'audience_count' => $campaign->recipients()->count()]);
            if ($page['next_cursor'] !== null) {
                self::dispatch($locked->id)->afterCommit();
            } else {
                RefreshBiCampaignEligibility::dispatch($locked->id)->afterCommit();
            }
        });
    }

    public function failed(?\Throwable $e): void
    {
        $code = $e instanceof BiApiException ? $e->safeCode : 'import_failed';
        BiListImport::whereKey($this->importId)->whereNotIn('status', ['completed'])->update(['status' => 'failed', 'error_code' => $code]);
    }
}
