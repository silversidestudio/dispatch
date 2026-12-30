<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\DeliveryEvent;
use App\Models\Organisation;
use Illuminate\Support\Facades\DB;

class SendGridWarmupHealth
{
    /** Count unique recipients with authenticated, live SendGrid feedback in the window. */
    public function assess(Organisation $organisation): array
    {
        $settings = config('dispatch.sendgrid_warmup.health');
        $since = now('UTC')->subDays($settings['window_days']);
        $events = DeliveryEvent::query()
            ->where('organisation_id', $organisation->id)
            ->where('provider', 'sendgrid')
            ->where('simulated', false)
            ->where('event_key', 'like', 'sg-event-%')
            ->whereBetween('occurred_at', [$since, now('UTC')])
            ->whereIn('type', ['processed', 'delivered', 'deferred', 'bounce', 'blocked', 'dropped', 'spamreport']);
        $row = (clone $events)
            ->selectRaw('COUNT(DISTINCT campaign_recipient_id) as observed')
            ->selectRaw('COUNT(DISTINCT DATE(occurred_at)) as active_days')
            ->selectRaw("COUNT(DISTINCT CASE WHEN type = 'delivered' THEN campaign_recipient_id END) as delivered")
            ->selectRaw("COUNT(DISTINCT CASE WHEN type = 'bounce' THEN campaign_recipient_id END) as bounces")
            ->selectRaw("COUNT(DISTINCT CASE WHEN type = 'spamreport' THEN campaign_recipient_id END) as complaints")
            ->selectRaw("COUNT(DISTINCT CASE WHEN type = 'deferred' THEN campaign_recipient_id END) as deferrals")
            ->selectRaw("COUNT(DISTINCT CASE WHEN type IN ('blocked', 'dropped') THEN campaign_recipient_id END) as blocked")
            ->first();

        $counts = [];
        foreach (['observed', 'active_days', 'delivered', 'bounces', 'complaints', 'deferrals', 'blocked'] as $key) {
            $counts[$key] = (int) ($row->{$key} ?? 0);
        }
        $counts['provider_ip_blocks'] = 0;
        if ($organisation->sendgrid_warmup_ip_type === 'shared') {
            $classified = (clone $events)->where('type', 'blocked')->where('metadata->block_category', 'shared_ip_reputation')->select('id');
            $counts['provider_ip_blocks'] = (clone $events)->whereIn('id', clone $classified)->distinct()->count('campaign_recipient_id');
            $counts['blocked'] = (clone $events)->whereIn('type', ['blocked', 'dropped'])->whereNotIn('id', $classified)->distinct()->count('campaign_recipient_id');
        }
        $rates = [];
        foreach (['bounces', 'complaints', 'deferrals', 'blocked'] as $key) {
            $rates[$key] = $counts['observed'] ? 100 * $counts[$key] / $counts['observed'] : null;
        }
        $reasons = [];
        // A complaint is significant even in a small initial cohort.
        foreach (['complaints' => 'complaint_percent', 'bounces' => 'bounce_percent', 'deferrals' => 'deferred_percent', 'blocked' => 'blocked_percent'] as $metric => $threshold) {
            if (($metric === 'complaints' || $counts['observed'] >= 20)
                && $rates[$metric] !== null && $rates[$metric] > $settings[$threshold]) {
                $reasons[] = ucfirst($metric).' '.round($rates[$metric], 2).'% exceeds '.$settings[$threshold].'%.';
            }
        }
        $providerIpWarning = $counts['observed'] > 0 && $counts['observed'] >= 20
            && 100 * $counts['provider_ip_blocks'] / $counts['observed'] > $settings['blocked_percent'];
        $enough = $counts['delivered'] >= $settings['minimum_recipients']
            && $counts['active_days'] >= $settings['minimum_active_days'] && ! $providerIpWarning;

        return [
            'status' => $reasons ? 'unhealthy' : ($enough ? 'healthy' : 'insufficient'),
            'counts' => $counts,
            'rates' => $rates,
            'reasons' => $reasons,
            'provider_ip_warning' => $providerIpWarning,
            'window_days' => $settings['window_days'],
        ];
    }

    /** Refresh the persisted gate under the same organisation lock used for submissions. */
    public function refresh(int $organisationId): void
    {
        $candidate = Organisation::find($organisationId);
        if (! $candidate || ! $candidate->sendgrid_warmup_started_at) {
            return;
        }
        // Keep the event scan outside the organisation lock used by submissions.
        $health = $this->assess($candidate);
        DB::transaction(function () use ($organisationId, $health) {
            $organisation = Organisation::whereKey($organisationId)->lockForUpdate()->first();
            if (! $organisation || ! $organisation->sendgrid_warmup_started_at) {
                return;
            }
            $now = now('UTC');
            $changes = ['sendgrid_health_summary' => $health, 'sendgrid_health_checked_at' => $now];
            $stageStarted = $organisation->sendgrid_warmup_stage_started_at;
            if (! $stageStarted) {
                $stageStarted = $now;
                $changes['sendgrid_warmup_stage_started_at'] = $now;
            }
            if ($health['status'] === 'unhealthy' && ! $organisation->sendgrid_health_hold_at) {
                $changes['sendgrid_health_hold_at'] = $now;
                $changes['sendgrid_health_hold_reason'] = implode(' ', $health['reasons']);
                AuditLog::record('sendgrid.warmup_health_held', $organisation->id, ['reasons' => $health['reasons']]);
            }
            $stages = app(SendGridWarmupGuard::class)->stages();
            $index = (int) $organisation->sendgrid_warmup_stage_index;
            $next = $stages[$index + 1] ?? null;
            $current = $stages[$index] ?? null;
            if ($next && $current && ! $organisation->sendgrid_health_hold_at
                && $health['status'] === 'healthy' && ! $organisation->sendgrid_warmup_paused_at
                && $stageStarted->diffInSeconds($now) >= ((int) $next['day'] - (int) $current['day']) * 86400) {
                $changes['sendgrid_warmup_stage_index'] = $index + 1;
                $changes['sendgrid_warmup_stage_started_at'] = $now;
                AuditLog::record('sendgrid.warmup_stage_advanced', $organisation->id, ['stage_index' => $index + 1]);
            }
            $organisation->forceFill($changes)->save();
        }, 3);

        $organisation = Organisation::find($organisationId);
        if ($organisation?->sendgrid_health_hold_at && $organisation->status === 'active') {
            Campaign::where('organisation_id', $organisationId)->where('delivery_mode', 'sendgrid_live')
                ->whereIn('status', ['scheduled', 'processing', 'paused'])->orderBy('id')
                ->chunkById(100, function ($campaigns) use ($organisation) {
                    foreach ($campaigns as $campaign) {
                        app(InAppNotificationService::class)->campaignHealthHeld($campaign, $organisation);
                    }
                });
        }
    }
}
