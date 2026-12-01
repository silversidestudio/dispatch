<?php

namespace App\Services;

use App\Exceptions\BiApiException;
use App\Models\CampaignRecipient;
use App\Models\Suppression;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class BiEligibilityService
{
    public function refreshPendingBatch(int $campaignId, int $limit = 100): void
    {
        $rows = CampaignRecipient::where('campaign_id', $campaignId)
            ->whereNotNull('bi_contact_id')
            ->whereIn('status', ['pending', 'deferred'])
            ->where(function ($query) {
                $query->whereNull('bi_approval_status')
                    ->orWhere('bi_approval_status', '!=', 'approved')
                    ->orWhereNull('bi_approval_expires_at')
                    ->orWhere('bi_approval_expires_at', '<=', now());
            })
            ->orderBy('id')
            ->limit(min(100, max(1, $limit)))
            ->get();
        if ($rows->isNotEmpty()) {
            $this->refresh($rows);
        }
    }

    public function refreshRecipient(CampaignRecipient $recipient): void
    {
        $this->refresh(collect([$recipient]));
    }

    public function refreshBatch($rows): void
    {
        $this->refresh(collect($rows)->take(100));
    }

    private function refresh($rows): void
    {
        $first = $rows->first();
        if (! $first || ! $first->bi_contact_id || ! $first->bi_list_id) {
            return;
        }
        $organisationId = (int) $first->organisation_id;
        app(BiIntegrationAccess::class)->assertAllowed($organisationId);
        $payload = ['recipients' => $rows->map(fn ($r) => ['contact_id' => $r->bi_contact_id, 'email' => $r->email])->values()->all()];
        $result = app(BiApiClient::class)->request($organisationId, 'eligibility', 'POST', $payload, path: ['list' => $first->bi_list_id]);
        $decisions = $result['decisions'] ?? null;
        if (! is_array($decisions)) {
            throw new BiApiException('eligibility_response_invalid');
        }
        $expected = $rows->keyBy(fn ($r) => $r->bi_contact_id.'|'.$r->email);
        $seen = [];
        foreach ($decisions as $decision) {
            if (! is_array($decision) || ! is_string($decision['contact_id'] ?? null) || ! is_string($decision['email'] ?? null)) {
                continue;
            }
            $key = $decision['contact_id'].'|'.$decision['email'];
            $recipient = $expected->get($key);
            if (! $recipient) {
                continue;
            }
            $seen[$key] = true;
            $approved = ($decision['approved'] ?? false) === true;
            $expires = isset($decision['expires_at']) ? Carbon::parse($decision['expires_at'])->utc() : null;
            $expired = $approved && (! $expires || $expires->isPast());
            DB::transaction(function () use ($recipient, $approved, $expired, $expires) {
                $r = CampaignRecipient::whereKey($recipient->id)->lockForUpdate()->first();
                if (! $r || $r->email !== $recipient->email || $r->bi_contact_id !== $recipient->bi_contact_id || ! in_array($r->status, ['pending', 'deferred'], true)) {
                    return;
                }
                if (Suppression::where('organisation_id', $r->organisation_id)->where('email', $r->email)->exists()) {
                    $r->update(['status' => 'suppressed', 'bi_approval_status' => 'locally_suppressed', 'bi_approval_checked_at' => now(), 'bi_approval_expires_at' => null]);

                    return;
                }
                $r->update(['bi_approval_status' => $expired ? 'expired' : ($approved ? 'approved' : 'denied'), 'bi_approval_checked_at' => now(), 'bi_approval_expires_at' => $approved && ! $expired ? $expires : null, 'status' => $approved ? 'pending' : 'suppressed']);
            });
        }
        foreach ($rows as $recipient) {
            if (! isset($seen[$recipient->bi_contact_id.'|'.$recipient->email])) {
                CampaignRecipient::whereKey($recipient->id)->whereIn('status', ['pending', 'deferred'])->update(['bi_approval_status' => 'missing', 'bi_approval_checked_at' => now(), 'bi_approval_expires_at' => null]);
            }
        }
    }

    public function hasCurrentApproval(CampaignRecipient $recipient): bool
    {
        return $recipient->bi_contact_id
            && $recipient->bi_approval_status === 'approved'
            && $recipient->bi_approval_checked_at
            && $recipient->bi_approval_expires_at
            && $recipient->bi_approval_expires_at->isFuture()
            && ! Suppression::where('organisation_id', $recipient->organisation_id)->where('email', $recipient->email)->exists();
    }
}
