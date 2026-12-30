<?php

namespace App\Services;

use App\Jobs\SendCampaignQueueSummary;
use App\Models\Campaign;
use Illuminate\Support\Facades\DB;

final class CampaignQueueSummaryService
{
    public const FEEDBACK_DELAY_HOURS = 24;

    // Called while the campaign is locked, once per released wave. Auto-growth can span several batches.
    public function register(Campaign $campaign, int $first, int $last): void
    {
        $emails = $campaign->queue_summary_emails ?? [];
        if (! $emails || ! $campaign->recipients()->whereBetween('pacing_batch', [$first, $last])->exists()) {
            return;
        }
        DB::table('campaign_queue_summaries')->insertOrIgnore([
            'organisation_id' => $campaign->organisation_id, 'campaign_id' => $campaign->id,
            'first_batch' => $first, 'last_batch' => $last, 'emails' => json_encode($emails, JSON_THROW_ON_ERROR),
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
                    DB::table('campaign_queue_summaries')->where('id', $run->id)->update([
                        'status' => 'waiting', 'finished_at' => now(), 'report_at' => now()->addHours(self::FEEDBACK_DELAY_HOURS), 'updated_at' => now(),
                    ]);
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
                    $metrics = ['recipients' => $this->recipients($locked)->count(),
                        'statuses' => $this->recipients($locked)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all()];
                    $metrics['attempts'] = DB::table('delivery_attempts as a')->join('campaign_recipients as r', 'r.id', '=', 'a.campaign_recipient_id')
                        ->where('a.organisation_id', $locked->organisation_id)->where('r.campaign_id', $locked->campaign_id)
                        ->whereBetween('r.pacing_batch', [$locked->first_batch, $locked->last_batch])->count();
                    $metrics['events'] = DB::table('delivery_events as e')->join('campaign_recipients as r', 'r.id', '=', 'e.campaign_recipient_id')
                        ->where('e.organisation_id', $locked->organisation_id)->where('e.campaign_id', $locked->campaign_id)
                        ->whereBetween('r.pacing_batch', [$locked->first_batch, $locked->last_batch])
                        ->selectRaw('e.type, COUNT(DISTINCT r.id) as total')->groupBy('e.type')->pluck('total', 'type')->all();
                    DB::table('campaign_queue_summaries')->where('id', $run->id)->update(['status' => 'ready', 'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    foreach (json_decode($locked->emails, true, 512, JSON_THROW_ON_ERROR) as $email) {
                        DB::table('campaign_queue_summary_deliveries')->insertOrIgnore([
                            'campaign_queue_summary_id' => $run->id, 'email' => $email, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                });
            }
        });
        // A worker lost during SMTP handoff has an uncertain outcome. Do not blindly resend.
        DB::table('campaign_queue_summary_deliveries')->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'uncertain', 'last_error' => 'worker_handoff_unknown', 'updated_at' => now()]);
        DB::table('campaign_queue_summary_deliveries')->where('status', 'queued')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'pending', 'updated_at' => now()]);
        $ids = DB::table('campaign_queue_summary_deliveries')->where('status', 'pending')->where('attempts', '<', 5)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            if (DB::table('campaign_queue_summary_deliveries')->where('id', $id)->where('status', 'pending')->update(['status' => 'queued', 'updated_at' => now()])) {
                SendCampaignQueueSummary::dispatch((int) $id);
            }
        }
    }

    private function recipients(object $run)
    {
        return DB::table('campaign_recipients')->where('organisation_id', $run->organisation_id)->where('campaign_id', $run->campaign_id)
            ->whereBetween('pacing_batch', [$run->first_batch, $run->last_batch]);
    }
}
