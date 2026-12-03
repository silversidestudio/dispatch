<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\BiChangeReceipt;
use App\Models\BiSyncState;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use App\Services\BiApiClient;
use App\Services\BiIntegrationAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class SyncBiChangeFeed implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 90;

    public function __construct(public int $organisationId) {}

    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(BiApiClient $client): void
    {
        app(BiIntegrationAccess::class)->assertAllowed($this->organisationId);
        $state = BiSyncState::firstOrCreate(['organisation_id' => $this->organisationId]);
        $cursor = $state->cursor;
        $page = $client->request($this->organisationId, 'changes', 'GET', query: ['cursor' => $cursor, 'limit' => 200]);
        $changes = $page['data'] ?? null;
        $next = $page['next_cursor'] ?? null;
        if (! is_array($changes) || ! array_is_list($changes) || ($next !== null && (! is_string($next) || strlen($next) > 2000))) {
            throw new BiApiException('change_feed_response_invalid');
        }
        DB::transaction(function () use ($state, $cursor, $next, $changes) {
            $locked = BiSyncState::whereKey($state->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->cursor === $cursor, 409, 'Change cursor advanced in another worker.');
            foreach ($changes as $change) {
                if (! is_array($change) || ! is_string($change['change_id'] ?? null) || ! is_string($change['contact_id'] ?? null) || ! in_array($change['type'] ?? null, ['withdrawal', 'suppression', 'address_changed'], true)) {
                    throw new BiApiException('change_record_invalid');
                }
                $seen = BiChangeReceipt::where('organisation_id', $this->organisationId)->where('change_id', $change['change_id'])->exists();
                if ($seen) {
                    continue;
                }
                $email = $change['email'] ?? null;
                if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new BiApiException('change_email_invalid');
                }
                $email = strtolower(trim($email));
                $reason = match ($change['type']) {
                    'withdrawal' => 'unsubscribed', 'suppression' => 'administratively_blocked', 'address_changed' => 'administratively_blocked'
                };
                Suppression::firstOrCreate(['organisation_id' => $this->organisationId, 'email' => $email], ['reason' => $reason, 'evidence' => 'Applied from the authorised BI change feed.']);
                CampaignRecipient::where('organisation_id', $this->organisationId)->where('bi_contact_id', $change['contact_id'])->where('email', $email)->whereIn('status', ['pending', 'deferred'])->update(['status' => 'suppressed', 'bi_approval_status' => $change['type'], 'bi_approval_expires_at' => null]);
                BiChangeReceipt::create(['organisation_id' => $this->organisationId, 'change_id' => substr($change['change_id'], 0, 191), 'applied_at' => now()]);
            }
            $locked->cursor = $next;
            $locked->status = 'synced';
            $locked->error_code = null;
            $locked->last_success_at = now();
            $locked->save();
        });
        if ($next !== null) {
            self::dispatch($this->organisationId)->afterCommit();
        }
    }

    public function failed(?\Throwable $e): void
    {
        BiSyncState::updateOrCreate(['organisation_id' => $this->organisationId], ['status' => 'retrying', 'error_code' => $e instanceof BiApiException ? $e->safeCode : 'sync_failed']);
    }
}
