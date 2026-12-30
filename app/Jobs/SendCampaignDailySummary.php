<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\CampaignAlertMailer;
use App\Services\InAppNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class SendCampaignDailySummary implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = DB::transaction(function () {
            $row = DB::table('campaign_daily_summary_deliveries')->where('id', $this->deliveryId)->lockForUpdate()->first();
            if (! $row || $row->status !== 'queued') {
                return null;
            }
            DB::table('campaign_daily_summary_deliveries')->where('id', $row->id)->update([
                'status' => 'sending', 'attempts' => $row->attempts + 1, 'updated_at' => now(),
            ]);

            return $row;
        });
        if (! $delivery) {
            return;
        }
        $organisation = Organisation::whereKey($delivery->organisation_id)->where('status', 'active')->first();
        if (! $organisation) {
            $this->update(['status' => 'skipped', 'last_error' => 'company_unavailable']);

            return;
        }
        $runs = json_decode($delivery->metrics, true, 512, JSON_THROW_ON_ERROR)['runs'];
        $campaigns = Campaign::where('organisation_id', $organisation->id)->whereIn('id', array_column($runs, 'campaign_id'))->get()->keyBy('id');
        $totals = ['recipients' => 0, 'attempts' => 0, 'statuses' => [], 'events' => []];
        $details = [];
        foreach ($runs as $run) {
            $campaign = $campaigns->get($run['campaign_id']);
            if (! $campaign) {
                continue;
            }
            $metrics = $run['metrics'];
            $totals['recipients'] += $metrics['recipients'];
            $totals['attempts'] += $metrics['attempts'];
            foreach (['statuses', 'events'] as $group) {
                foreach ($metrics[$group] as $type => $count) {
                    $totals[$group][$type] = ($totals[$group][$type] ?? 0) + $count;
                }
            }
            $details[] = $campaign->name.': '.$metrics['recipients'].' recipients';
        }
        $lines = ["Daily sending summary for {$delivery->summary_date} (UTC)", "Campaign recipient entries: {$totals['recipients']}",
            "Submission attempts: {$totals['attempts']}", 'Submission status'];
        foreach ($totals['statuses'] as $status => $count) {
            $lines[] = ucfirst(str_replace('_', ' ', $status)).": $count";
        }
        $lines[] = 'Provider feedback (recipients per campaign)';
        foreach (['processed', 'delivered', 'deferred', 'bounce', 'blocked', 'dropped', 'spamreport', 'unsubscribe'] as $type) {
            $lines[] = ucfirst($type).': '.($totals['events'][$type] ?? 0);
        }
        $lines[] = 'Campaign groups';
        array_push($lines, ...$details);
        $lines[] = 'Includes opted-in groups completed on this UTC date. Later feedback may still arrive. Delivered means accepted by the receiving server. Simulated activity, if included, is not external delivery.';
        $lines[] = 'View workspace: '.url("/organisations/{$organisation->id}");
        try {
            app(CampaignAlertMailer::class)->send($organisation, $delivery->email, config('app.name').': daily sending summary', implode("\n", $lines));
        } catch (\Throwable $exception) {
            $attempt = $delivery->attempts + 1;
            $this->update(['status' => $attempt >= 5 ? 'failed' : 'pending', 'last_error' => class_basename($exception),
                'next_attempt_at' => now()->addMinutes(min(60, 2 ** $attempt))]);

            return;
        }
        $logged = in_array(config('mail.default'), ['log', 'array'], true);
        $this->update(['status' => $logged ? 'logged' : 'sent', 'sent_at' => $logged ? null : now(), 'last_error' => null]);
        app(InAppNotificationService::class)->dailySummaryEmailHandedToMailer($organisation, $delivery->email, $delivery->id, $logged);
    }

    private function update(array $values): void
    {
        DB::table('campaign_daily_summary_deliveries')->where('id', $this->deliveryId)->update([...$values, 'updated_at' => now()]);
    }
}
