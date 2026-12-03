<?php

namespace App\Services;

use App\Jobs\SendBiDeliveryFeedback;
use App\Models\BiDeliveryOutbox;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\DeliveryEvent;
use Illuminate\Support\Str;

final class BiDeliveryFeedbackService
{
    public function enqueue(DeliveryEvent $event, CampaignRecipient $recipient, Campaign $campaign, string $classification): void
    {
        if (! app(BiIntegrationAccess::class)->allows($campaign->organisation_id)) {
            return;
        }
        $eventId = (string) Str::uuid();
        $payload = [
            'event_id' => $eventId,
            'contact_id' => $recipient->bi_contact_id,
            'business_id' => $recipient->bi_business_id,
            'email' => $recipient->email,
            'type' => $classification,
            'occurred_at' => ($event->occurred_at ?? now())->utc()->format('Y-m-d\TH:i:s\Z'),
            'provider' => $event->provider,
            'provider_message_id' => $event->provider_message_id,
            'diagnostic' => $event->metadata['diagnostic'] ?? null,
        ];
        $outbox = BiDeliveryOutbox::firstOrCreate(['delivery_event_id' => $event->id], ['organisation_id' => $campaign->organisation_id, 'event_id' => $eventId, 'payload' => $payload, 'status' => 'pending', 'next_attempt_at' => now()]);
        if ($outbox->wasRecentlyCreated) {
            SendBiDeliveryFeedback::dispatch($outbox->id)->afterCommit();
        }
    }
}
