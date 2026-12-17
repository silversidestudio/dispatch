<?php

namespace App\Services;

use App\Exceptions\WarmupSubmissionBlocked;
use App\Models\Campaign;
use App\Models\DeliveryAttempt;
use App\Models\Organisation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SendGridWarmupGuard
{
    /** @return array<int, int> */
    public function allowedBatchSizes(Organisation $organisation): array
    {
        $dailyLimit = $this->dailyLimit($organisation);

        return array_values(array_filter(Campaign::PACING_BATCH_SIZES, fn (int $size) => $size <= $dailyLimit));
    }

    public function configurationError(Organisation $organisation): ?string
    {
        if (! in_array($organisation->sendgrid_warmup_ip_type, ['shared', 'dedicated'], true)) {
            return 'A platform administrator must confirm whether this SendGrid account uses shared or dedicated IP sending.';
        }
        if ($organisation->sendgrid_warmup_ip_type === 'dedicated' && ! $organisation->sendgrid_native_warmup_confirmed_at) {
            return 'A platform administrator must confirm that SendGrid’s dedicated IP warm-up is configured before live sending.';
        }
        if ($organisation->sendgrid_warmup_paused_at) {
            return 'Live SendGrid sending is paused'.($organisation->sendgrid_warmup_pause_reason ? ': '.$organisation->sendgrid_warmup_pause_reason : '.');
        }
        if ($organisation->sendgrid_health_hold_at) {
            return 'Live SendGrid sending is held for a health review. A platform administrator must review the feedback.';
        }
        $started = $organisation->sendgrid_warmup_started_at;
        $checked = $organisation->sendgrid_health_checked_at;
        if ($started && ($checked ?? $started)->lt(now('UTC')->subMinutes(15))) {
            return 'SendGrid health checks are overdue. Check the scheduler before sending.';
        }
        if ($organisation->sendgrid_account_started_at?->isFuture()) {
            return 'The SendGrid account start date must be today or earlier.';
        }

        return null;
    }

    public function configured(Organisation $organisation): bool
    {
        return $this->configurationError($organisation) === null;
    }

    /** Only the stage approved by the scheduled health review can set the cap. */
    public function dailyLimit(Organisation $organisation): int
    {
        $stages = $this->stages();
        $index = (int) $organisation->sendgrid_warmup_stage_index;
        // An invalid stage after a configuration change falls back to the first stage.
        return (int) ($stages[$index]['daily_limit'] ?? $stages[0]['daily_limit']);
    }

    /** @return array<int, array{day:int,daily_limit:int}> */
    public function stages(): array
    {
        $maximum = max(1, (int) config('dispatch.sendgrid_warmup.maximum_daily_limit', 20000));
        $stages = collect(config('dispatch.sendgrid_warmup.stages', []))
            ->filter(fn ($stage) => is_array($stage) && isset($stage['day'], $stage['daily_limit']))
            ->map(fn (array $stage) => ['day' => max(0, (int) $stage['day']), 'daily_limit' => min($maximum, max(1, (int) $stage['daily_limit']))])
            ->sortBy('day')
            ->unique('day')
            ->values()
            ->all();

        return $stages ?: [['day' => 0, 'daily_limit' => min(50, $maximum)]];
    }

    public function campaignBatchError(Campaign $campaign, ?Organisation $organisation = null): ?string
    {
        $organisation ??= Organisation::find($campaign->organisation_id);
        if (! $organisation) {
            return 'The company’s SendGrid warm-up settings are unavailable.';
        }
        if ($error = $this->configurationError($organisation)) {
            return $error;
        }
        $batchSize = (int) ($campaign->snapshot['pacing']['batch_size'] ?? $campaign->pacing_batch_size ?? 0);
        if (! in_array($batchSize, $this->allowedBatchSizes($organisation), true)) {
            return 'This campaign’s batch size is above the current automatic SendGrid warm-up limit. Choose a smaller batch or wait for the next warm-up stage.';
        }

        return null;
    }

    public function dailyUsed(int $organisationId, ?string $day = null): int
    {
        $day ??= now('UTC')->toDateString();
        $budget = DB::table('sendgrid_warmup_budgets')
            ->where('organisation_id', $organisationId)
            ->where('usage_date', $day)
            ->value('reserved');

        // Preserve same-day submissions already recorded before this budget was created.
        return $budget === null ? $this->legacyDailySubmissions($organisationId, $day) : (int) $budget;
    }

    private function legacyDailySubmissions(int $organisationId, string $day): int
    {
        $start = Carbon::parse($day, 'UTC')->startOfDay();

        return (int) DB::table('delivery_attempts')
            ->join('campaign_recipients', 'campaign_recipients.id', '=', 'delivery_attempts.campaign_recipient_id')
            ->join('campaigns', 'campaigns.id', '=', 'campaign_recipients.campaign_id')
            ->where('campaigns.organisation_id', $organisationId)
            ->where('campaigns.snapshot->delivery_mode', 'sendgrid_live')
            ->where('delivery_attempts.provider', 'sendgrid')
            ->whereIn('delivery_attempts.outcome', ['accepted', 'rejected', 'deferred', 'uncertain'])
            ->where('delivery_attempts.started_at', '>=', $start)
            ->where('delivery_attempts.started_at', '<', $start->copy()->addDay())
            ->count();
    }

    public function remaining(Organisation $organisation): int
    {
        if (! $this->configured($organisation)) {
            return 0;
        }

        return max(0, $this->dailyLimit($organisation) - $this->dailyUsed($organisation->id));
    }

    /** Safe, aggregate-only status for platform controls and campaign review. */
    public function summary(Organisation $organisation): array
    {
        $used = $this->dailyUsed($organisation->id);
        $stages = $this->stages();
        $startedAt = $organisation->sendgrid_warmup_started_at;
        $reference = $organisation->sendgrid_warmup_paused_at ?? now('UTC');
        $day = $startedAt ? $this->elapsedRampDays($startedAt, $reference) : 0;
        $currentStage = isset($stages[(int) $organisation->sendgrid_warmup_stage_index])
            ? (int) $organisation->sendgrid_warmup_stage_index : 0;
        $nextStage = $stages[$currentStage + 1] ?? null;
        $current = $stages[$currentStage];
        $stageStarted = $organisation->sendgrid_warmup_stage_started_at;
        $nextStageAt = $nextStage && $stageStarted && ! $organisation->sendgrid_warmup_paused_at && ! $organisation->sendgrid_health_hold_at
            ? $stageStarted->copy()->addDays((int) $nextStage['day'] - (int) $current['day']) : null;
        $now = now('UTC');
        $nextReview = $now->copy()->startOfMinute()->addMinutes(5 - ($now->minute % 5));
        $dailyLimit = $this->dailyLimit($organisation);
        $configured = $this->configured($organisation);

        return [
            'configured' => $configured,
            'configuration_error' => $this->configurationError($organisation),
            'account_started_at' => $organisation->sendgrid_account_started_at?->toDateString(),
            'account_age_days' => $organisation->sendgrid_account_started_at?->diffInDays(now('UTC')->startOfDay()),
            'ip_type' => $organisation->sendgrid_warmup_ip_type,
            'native_warmup_confirmed' => (bool) $organisation->sendgrid_native_warmup_confirmed_at,
            'warmup_started_at' => $startedAt?->toDateTimeString(),
            'warmup_day' => $startedAt ? $day + 1 : 1,
            'stage_number' => $currentStage + 1,
            'stage_count' => count($stages),
            'next_stage_day' => $nextStage['day'] ?? null,
            'next_stage_earliest_at' => $nextStageAt?->utc()->toIso8601String(),
            'next_health_review_at' => $nextReview->toIso8601String(),
            'next_daily_reset_at' => $now->copy()->startOfDay()->addDay()->toIso8601String(),
            'stage_started_at' => $organisation->sendgrid_warmup_stage_started_at?->toDateTimeString(),
            'health' => $organisation->sendgrid_health_summary,
            'health_checked_at' => $organisation->sendgrid_health_checked_at?->toDateTimeString(),
            'health_hold_at' => $organisation->sendgrid_health_hold_at?->toDateTimeString(),
            'health_hold_reason' => $organisation->sendgrid_health_hold_reason,
            'daily_limit' => $dailyLimit,
            'maximum_batch_size' => $dailyLimit,
            'allowed_batch_sizes' => $this->allowedBatchSizes($organisation),
            'daily_limit_ceiling' => (int) config('dispatch.sendgrid_warmup.maximum_daily_limit', 20000),
            'daily_used' => $used,
            'daily_remaining' => $configured ? max(0, $dailyLimit - $used) : 0,
            'paused_at' => $organisation->sendgrid_warmup_paused_at?->toDateTimeString(),
            'pause_reason' => $organisation->sendgrid_warmup_pause_reason,
            'reviewed_at' => $organisation->sendgrid_warmup_reviewed_at,
            'stages' => $stages,
        ];
    }

    public function blockReason(Organisation $organisation): ?string
    {
        if ($this->configurationError($organisation)) {
            return $organisation->sendgrid_warmup_paused_at ? 'warmup_paused' : 'warmup_configuration_missing';
        }

        return $this->remaining($organisation) < 1 ? 'warmup_daily_limit_reached' : null;
    }

    private function elapsedRampDays(Carbon $startedAt, Carbon $reference): int
    {
        return max(0, intdiv((int) $startedAt->diffInSeconds($reference), 86400));
    }

    public function nextDailyWindowSeconds(): int
    {
        $now = now('UTC');

        return max(1, $now->copy()->startOfDay()->addDay()->timestamp - $now->timestamp);
    }

    /** Reserve before contacting SendGrid; retries never release an uncertain slot. */
    public function reserve(int $organisationId, string $correlation, ?int $campaignRecipientId = null): void
    {
        $hash = hash('sha256', $correlation);
        DB::transaction(function () use ($organisationId, $hash, $campaignRecipientId, $correlation) {
            $organisation = Organisation::whereKey($organisationId)->lockForUpdate()->first();
            if (! $organisation || $this->configurationError($organisation)) {
                throw new WarmupSubmissionBlocked($organisation?->sendgrid_warmup_paused_at ? 'warmup_paused' : 'warmup_configuration_missing');
            }
            $attempt = DeliveryAttempt::where('correlation_id', $correlation)->first();
            if ($attempt) {
                $campaign = Campaign::whereHas('recipients', fn ($q) => $q->whereKey($attempt->campaign_recipient_id))->first();
                if ($campaign && $this->campaignBatchError($campaign, $organisation)) {
                    throw new WarmupSubmissionBlocked('warmup_batch_no_longer_approved');
                }
            }
            if (! $organisation->sendgrid_warmup_started_at) {
                $organisation->sendgrid_warmup_started_at = now('UTC');
                $organisation->sendgrid_warmup_stage_started_at = now('UTC');
                $organisation->save();
            }
            $day = now('UTC')->toDateString();
            DB::table('sendgrid_warmup_budgets')->insertOrIgnore([
                'organisation_id' => $organisationId,
                'usage_date' => $day,
                'reserved' => $this->legacyDailySubmissions($organisationId, $day),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $budget = DB::table('sendgrid_warmup_budgets')
                ->where('organisation_id', $organisationId)
                ->where('usage_date', $day)
                ->lockForUpdate()
                ->first();
            if (! $budget) {
                throw new WarmupSubmissionBlocked('warmup_configuration_missing');
            }
            if (DB::table('sendgrid_warmup_reservations')->where('correlation_hash', $hash)->exists()) {
                throw new WarmupSubmissionBlocked('warmup_attempt_already_reserved');
            }
            if ($budget->reserved >= $this->dailyLimit($organisation)) {
                throw new WarmupSubmissionBlocked('warmup_daily_limit_reached', $this->nextDailyWindowSeconds());
            }

            DB::table('sendgrid_warmup_reservations')->insert([
                'organisation_id' => $organisationId,
                'usage_date' => $day,
                'correlation_hash' => $hash,
                'campaign_recipient_id' => $campaignRecipientId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('sendgrid_warmup_budgets')->where('id', $budget->id)->increment('reserved', 1, ['updated_at' => now()]);
        }, 3);
    }
}
