<?php

namespace App\Jobs;

use App\Exceptions\BiApiException;
use App\Models\BiDeliveryOutbox;
use App\Services\BiApiClient;
use App\Services\BiIntegrationAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBiDeliveryFeedback implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    public int $timeout = 30;

    public function __construct(public int $outboxId) {}

    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(BiApiClient $client): void
    {
        $row = BiDeliveryOutbox::find($this->outboxId);
        if (! $row || $row->status !== 'pending') {
            return;
        }
        if (! app(BiIntegrationAccess::class)->allows($row->organisation_id)) {
            return;
        }
        try {
            $response = $client->request($row->organisation_id, 'delivery_feedback', 'POST', $row->payload);
            if (($response['_status'] ?? null) !== 204) {
                throw new BiApiException('acknowledgement_unexpected');
            }
            $row->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'attempts' => $row->attempts + 1, 'last_http_status' => 204, 'error_code' => null]);
        } catch (BiApiException $e) {
            $row->attempts++;
            $row->last_http_status = $e->httpStatus;
            $row->error_code = $e->safeCode;
            if ($e->safeCode === 'conflict') {
                $row->status = 'conflict';
            } elseif ($e->httpStatus && $e->httpStatus >= 400 && $e->httpStatus < 500 && $e->httpStatus !== 429) {
                $row->status = 'rejected';
            } else {
                $row->next_attempt_at = now()->addSeconds($e->retryAfter ?? min(3600, 30 * (2 ** min($row->attempts, 6))));
            }
            $row->save();
            if ($row->status === 'pending') {
                $this->release(max(10, $e->retryAfter ?? 60));
            }
        } catch (\Throwable) {
            $row->increment('attempts');
            $row->update(['error_code' => 'unexpected_failure', 'next_attempt_at' => now()->addMinutes(5)]);
            $this->release(300);
        }
    }
}
