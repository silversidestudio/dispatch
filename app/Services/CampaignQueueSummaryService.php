<?php

namespace App\Services;

use App\Jobs\SendCampaignQueueSummary;
use App\Jobs\SendCampaignDailySummary;
use App\Models\Campaign;
use Illuminate\Support\Facades\DB;

final class CampaignQueueSummaryService
{
    public const FEEDBACK_DELAY_HOURS = 24;

    // Called while the campaign is locked, once per released wave. Auto-growth can span several batches.
    public function register(Campaign $campaign, int $first, int $last): void
    {
        $emails = $campaign->queue_summary_emails ?? [];
        if (! $emails || (! $campaign->queue_completion_notifications && ! $campaign->queue_daily_summary)
            || ! $campaign->recipients()->whereBetween('pacing_batch', [$first, $last])->exists()) {
            return;
        }
        DB::table('campaign_queue_summaries')->insertOrIgnore([
            'organisation_id' => $campaign->organisation_id, 'campaign_id' => $campaign->id,
            'first_batch' => $first, 'last_batch' => $last, 'emails' => json_encode($emails, JSON_THROW_ON_ERROR),
            'report_mode' => 'activity', 'notify_on_finish' => (bool) $campaign->queue_completion_notifications,
            'daily_summary' => (bool) $campaign->queue_daily_summary,
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function processDue(): void
    {
        DB::table('campaign_queue_summaries')->where('status', 'open')->orderBy('id')->chunkById(100, function ($runs) {
            foreach ($runs as $run) {
                DB::transaction(function () use ($run) {
                    $locked = DB::table('campaign_queue_summaries')->where('id', $run->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== 'open' || $this->recipients($locked)->whereIn('status', ['pending', 'deferred', 'submitting', 'uncertain'])->exists()) {
                        return;
                    }
                    if ($locked->report_mode === 'legacy') {
                        DB::table('campaign_queue_summaries')->where('id', $run->id)->update([
                            'status' => 'waiting', 'finished_at' => now(), 'report_at' => now()->addHours(self::FEEDBACK_DELAY_HOURS), 'updated_at' => now(),
                        ]);
                        return;
                    }
                    DB::table('campaign_queue_summaries')->where('id', $run->id)->update([
                        'status' => 'ready', 'finished_at' => now(), 'report_at' => $locked->notify_on_finish ? now() : null,
                        'metrics' => json_encode($this->metrics($locked), JSON_THROW_ON_ERROR), 'updated_at' => now(),
                    ]);
                    if ($locked->notify_on_finish) {
                        $this->createRunDeliveries($locked);
                    }
                });
            }
        });
        DB::table('campaign_queue_summaries')->where('status', 'waiting')->where('report_at', '<=', now())->orderBy('id')->chunkById(100, function ($runs) {
            foreach ($runs as $run) {
                DB::transaction(function () use ($run) {
                    $locked = DB::table('campaign_queue_summaries')->where('id', $run->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== 'waiting') {
                        return;
                    }
                    $metrics = $this->metrics($locked);
                    DB::table('campaign_queue_summaries')->where('id', $run->id)->update(['status' => 'ready', 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    $this->createRunDeliveries($locked);
                });
            }
        });
        $this->prepareDailyReports();
        $this->dispatchDue('campaign_queue_summary_deliveries', fn ($id) => SendCampaignQueueSummary::dispatch($id));
        $this->dispatchDue('campaign_daily_summary_deliveries', fn ($id) => SendCampaignDailySummary::dispatch($id));
    }

    private function dispatchDue(string $table, callable $dispatch): void
    {
        // A worker lost during SMTP handoff has an uncertain outcome. Do not blindly resend.
        DB::table($table)->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'uncertain', 'last_error' => 'worker_handoff_unknown', 'updated_at' => now()]);
        DB::table($table)->where('status', 'queued')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'pending', 'updated_at' => now()]);
        $ids = DB::table($table)->where('status', 'pending')->where('attempts', '<', 5)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            if (DB::table($table)->where('id', $id)->where('status', 'pending')->update(['status' => 'queued', 'updated_at' => now()])) {
                $dispatch((int) $id);
            }
        }
    }

    private function createRunDeliveries(object $run): void
    {
        foreach (json_decode($run->emails, true, 512, JSON_THROW_ON_ERROR) as $email) {
            DB::table('campaign_queue_summary_deliveries')->insertOrIgnore([
                'campaign_queue_summary_id' => $run->id, 'email' => $email, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function metrics(object $run): array
    {
        $metrics = ['recipients' => $this->recipients($run)->count(),
            'statuses' => $this->recipients($run)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all()];
        $metrics['attempts'] = DB::table('delivery_attempts as a')->join('campaign_recipients as r', 'r.id', '=', 'a.campaign_recipient_id')
            ->where('a.organisation_id', $run->organisation_id)->where('r.campaign_id', $run->campaign_id)
            ->whereBetween('r.pacing_batch', [$run->first_batch, $run->last_batch])->count();
        $metrics['events'] = DB::table('delivery_events as e')->join('campaign_recipients as r', 'r.id', '=', 'e.campaign_recipient_id')
            ->where('e.organisation_id', $run->organisation_id)->where('e.campaign_id', $run->campaign_id)
            ->whereBetween('r.pacing_batch', [$run->first_batch, $run->last_batch])
            ->selectRaw('e.type, COUNT(DISTINCT r.id) as total')->groupBy('e.type')->pluck('total', 'type')->all();

        return $metrics;
    }

    private function prepareDailyReports(): void
    {
        // Report completed groups by UTC completion date, at 09:00 UTC the following day.
        $before = now('UTC')->startOfDay();
        if (now('UTC')->hour < 9) {
            $before->subDay();
        }
        $days = DB::table('campaign_queue_summaries')->where('report_mode', 'activity')->where('daily_summary', true)
            ->where('status', 'ready')->whereNull('daily_processed_at')->where('finished_at', '<', $before)
            ->selectRaw('organisation_id, DATE(finished_at) as summary_date')->distinct()->limit(100)->get();
        foreach ($days as $day) {
            DB::transaction(function () use ($day) {
                $runs = DB::table('campaign_queue_summaries')->where('organisation_id', $day->organisation_id)
                    ->where('report_mode', 'activity')->where('daily_summary', true)->where('status', 'ready')
                    ->whereDate('finished_at', $day->summary_date)->orderBy('id')->lockForUpdate()->get();
                if ($runs->isEmpty() || $runs->every(fn ($run) => $run->daily_processed_at !== null)) {
                    return;
                }
                $byEmail = [];
                foreach ($runs as $run) {
                    $metrics = $this->metrics($run); // Include feedback received since the immediate notification.
                    foreach (json_decode($run->emails, true, 512, JSON_THROW_ON_ERROR) as $email) {
                        $key = strtolower($email);
                        $byEmail[$key]['runs'][] = ['campaign_id' => $run->campaign_id, 'metrics' => $metrics];
                    }
                }
                foreach ($byEmail as $email => $report) {
                    DB::table('campaign_daily_summary_deliveries')->insertOrIgnore([
                        'organisation_id' => $day->organisation_id, 'summary_date' => $day->summary_date,
                        'email' => $email, 'metrics' => json_encode($report, JSON_THROW_ON_ERROR),
                        'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('campaign_queue_summaries')->whereIn('id', $runs->pluck('id'))->update(['daily_processed_at' => now(), 'updated_at' => now()]);
            }, 3);
        }
    }

    private function recipients(object $run)
    {
        return DB::table('campaign_recipients')->where('organisation_id', $run->organisation_id)->where('campaign_id', $run->campaign_id)
            ->whereBetween('pacing_batch', [$run->first_batch, $run->last_batch]);
    }
}
