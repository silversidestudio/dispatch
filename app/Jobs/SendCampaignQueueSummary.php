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

class SendCampaignQueueSummary implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = DB::transaction(function () {
            $row = DB::table('campaign_queue_summary_deliveries')->where('id', $this->deliveryId)->lockForUpdate()->first();
            if (! $row || $row->status !== 'queued') {
                return null;
            }
            DB::table('campaign_queue_summary_deliveries')->where('id', $row->id)->update([
                'status' => 'sending', 'attempts' => $row->attempts + 1, 'updated_at' => now(),
            ]);

            return $row;
        });
        if (! $delivery) {
            return;
        }
        $run = DB::table('campaign_queue_summaries')->where('id', $delivery->campaign_queue_summary_id)->first();
        $organisation = $run ? Organisation::whereKey($run->organisation_id)->where('status', 'active')->first() : null;
        $campaign = $run ? Campaign::where('organisation_id', $run->organisation_id)->find($run->campaign_id) : null;
        if (! $organisation || ! $campaign) {
            $this->update(['status' => 'skipped', 'last_error' => 'campaign_or_company_unavailable']);

            return;
        }
        $metrics = json_decode($run->metrics, true, 512, JSON_THROW_ON_ERROR);
        $lines = ["Campaign: {$campaign->name}", "Queue run: {$run->first_batch}–{$run->last_batch}",
            "Recipients: {$metrics['recipients']}", 'Submission attempts: '.($metrics['attempts'] ?? 0), 'Submission status'];
        foreach ($metrics['statuses'] as $status => $count) {
            $lines[] = ucfirst(str_replace('_', ' ', $status)).": $count";
        }
        $lines[] = 'Provider feedback (unique recipients)';
        foreach (['processed', 'delivered', 'deferred', 'bounce', 'blocked', 'dropped', 'spamreport', 'unsubscribe'] as $type) {
            $lines[] = ucfirst($type).': '.($metrics['events'][$type] ?? 0);
        }
        $lines[] = $run->report_mode === 'legacy'
            ? 'Feedback is a snapshot after the 24-hour wait; later events may still arrive. Delivered means accepted by the receiving server.'
            : 'This group has finished submission. Provider feedback may arrive later. Delivered means accepted by the receiving server.';
        if (($campaign->snapshot['delivery_mode'] ?? '') === 'simulation') {
            array_unshift($lines, 'Simulation only. No external messages were sent.');
        }
        $lines[] = 'View campaign: '.url("/organisations/{$organisation->id}/campaigns/{$campaign->id}");
        try {
            app(CampaignAlertMailer::class)->send($organisation, $delivery->email, config('app.name').($run->report_mode === 'legacy' ? ': queue run summary' : ': sending group finished'), implode("\n", $lines));
        } catch (\Throwable $exception) {
            $attempt = $delivery->attempts + 1;
            $this->update(['status' => $attempt >= 5 ? 'failed' : 'pending', 'last_error' => class_basename($exception),
                'next_attempt_at' => now()->addMinutes(min(60, 2 ** $attempt))]);

            return;
        }
        $logged = in_array(config('mail.default'), ['log', 'array'], true);
        $this->update(['status' => $logged ? 'logged' : 'sent', 'sent_at' => $logged ? null : now(), 'last_error' => null]);
        app(InAppNotificationService::class)->summaryEmailHandedToMailer($campaign, $delivery->email, $delivery->id, $logged);
    }

    private function update(array $values): void
    {
        DB::table('campaign_queue_summary_deliveries')->where('id', $this->deliveryId)->update([...$values, 'updated_at' => now()]);
    }
}
