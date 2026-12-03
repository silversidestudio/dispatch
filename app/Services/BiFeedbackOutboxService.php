<?php

namespace App\Services;

use App\Jobs\SendBiSuppressionFeedback;
use App\Models\BiFeedbackOutbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BiFeedbackOutboxService
{
    public function enqueue(int $organisationId, string $email, string $type, \DateTimeInterface|string|null $occurredAt = null): ?BiFeedbackOutbox
    {
        if (! app(BiIntegrationAccess::class)->allows($organisationId)) {
            return null;
        }
        abort_unless(in_array($type, ['unsubscribe', 'objection', 'complaint'], true), 422);
        $when = $occurredAt ? Carbon::parse($occurredAt, 'UTC')->utc() : now('UTC');
        $uuid = (string) Str::uuid();
        $payload = ['event_id' => $uuid, 'email' => strtolower(trim($email)), 'type' => $type, 'occurred_at' => $when->format('Y-m-d\TH:i:s\Z')];

        return DB::transaction(function () use ($organisationId, $uuid, $payload) {
            $outbox = BiFeedbackOutbox::create(['organisation_id' => $organisationId, 'event_id' => $uuid, 'payload' => $payload, 'status' => 'pending', 'next_attempt_at' => now()]);
            SendBiSuppressionFeedback::dispatch($outbox->id)->afterCommit();

            return $outbox;
        });
    }
}
