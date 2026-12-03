<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\Suppression;
use App\Models\WebhookReceipt;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class SmtpWebhookService
{
    public function verify(string $body, string $timestamp, string $signature): bool
    {
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('dispatch.smtp.signature_tolerance', 300)) {
            return false;
        }
        $secret = (string) config('dispatch.smtp.webhook_secret');
        if ($secret === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        return hash_equals($expected, strtolower(trim($signature)));
    }

    public function ingest(int $organisationId, array $event): void
    {
        $id = (string) ($event['event_id'] ?? '');
        $correlation = (string) ($event['correlation_id'] ?? '');
        $type = (string) ($event['event'] ?? '');
        $known = ['accepted', 'delivered', 'temporary_failure', 'permanent_recipient_failure', 'sender_policy_rejection', 'open', 'click', 'unsubscribe', 'complaint', 'objection'];
        abort_unless($id !== '' && strlen($id) <= 191 && $correlation !== '' && strlen($correlation) <= 64 && in_array($type, $known, true), 422);
        $eventKey = hash('sha256', 'smtp:'.$organisationId.':'.$id);
        DB::transaction(function () use ($organisationId, $event, $correlation, $type, $eventKey) {
            if (WebhookReceipt::where('event_key', $eventKey)->exists()) {
                return;
            }
            $attempt = DeliveryAttempt::where('organisation_id', $organisationId)->where('provider', 'smtp')->where('correlation_id', $correlation)->first();
            if (! $attempt) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['status' => 'quarantined', 'reason' => 'unmatched_correlation']);

                return;
            }
            $recipient = CampaignRecipient::where('organisation_id', $organisationId)->find($attempt->campaign_recipient_id);
            if (! $recipient) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['status' => 'quarantined', 'reason' => 'recipient_missing']);

                return;
            }
            $campaign = Campaign::where('organisation_id', $organisationId)->find($recipient->campaign_id);
            if (! $campaign || ($campaign->snapshot['delivery_mode'] ?? '') !== 'smtp_live' || $recipient->email === '' || (isset($event['email_hash']) && ! hash_equals(hash('sha256', strtolower(trim($recipient->email))), (string) $event['email_hash']))) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['status' => 'quarantined', 'reason' => 'correlation_mismatch']);

                return;
            }
            if (($type === 'open' && ! ($campaign->snapshot['open_tracking'] ?? false)) || ($type === 'click' && ! ($campaign->snapshot['click_tracking'] ?? false))) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['delivery_attempt_id' => $attempt->id, 'status' => 'ignored', 'reason' => 'tracking_disabled']);

                return;
            }
            $occurred = isset($event['occurred_at']) ? Carbon::parse($event['occurred_at'])->utc() : now('UTC');
            if ($occurred->gt(now()->addMinutes(5))) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['status' => 'quarantined', 'reason' => 'future_event']);

                return;
            }
            $url = $type === 'click' ? app(WebhookService::class)->safeUrl($event['url'] ?? null) : null;
            if ($type === 'click' && ! $url) {
                WebhookReceipt::firstOrCreate(['event_key' => $eventKey], ['status' => 'ignored', 'reason' => 'unsafe_or_excluded_url']);

                return;
            }
            WebhookReceipt::create(['event_key' => $eventKey, 'delivery_attempt_id' => $attempt->id, 'status' => 'processed']);
            $storedType = match ($type) {
                'permanent_recipient_failure' => 'hard_bounce',
                'temporary_failure' => 'deferred',
                'sender_policy_rejection' => 'sender_rejected',
                default => $type,
            };
            DeliveryEvent::create(['organisation_id' => $organisationId, 'campaign_id' => $campaign->id, 'campaign_recipient_id' => $recipient->id, 'delivery_attempt_id' => $attempt->id, 'type' => $storedType, 'provider' => 'smtp', 'simulated' => false, 'event_key' => 'smtp-event-'.$eventKey, 'occurred_at' => $occurred, 'provider_message_id' => $attempt->provider_message_id ?: null, 'url' => $url, 'metadata' => ['response_code' => preg_match('/^[245][0-9]{2}$/', (string) ($event['response_code'] ?? ''), $m) ? $m[0] : null, 'diagnostic' => in_array($type, ['temporary_failure', 'permanent_recipient_failure', 'sender_policy_rejection'], true) ? substr(preg_replace('/[^A-Za-z0-9_. -]/', '', (string) ($event['diagnostic_code'] ?? '')), 0, 100) : null]]);
            if (in_array($type, ['accepted', 'delivered'], true) && $attempt->outcome !== 'accepted') {
                $attempt->update(['outcome' => 'accepted', 'finished_at' => now(), 'diagnostic_code' => 'confirmed_by_smtp_feedback']);
                $recipient->update(['status' => 'accepted']);
            }
            if (in_array($type, ['accepted', 'temporary_failure', 'delivered', 'permanent_recipient_failure', 'sender_policy_rejection'], true)) {
                $status = match ($type) {
                    'accepted' => 'processed', 'temporary_failure' => 'deferred', 'delivered' => 'delivered', 'permanent_recipient_failure' => 'hard_bounce', 'sender_policy_rejection' => 'sender_rejected'
                };
                $rank = ['queued' => 0, 'processed' => 1, 'deferred' => 2, 'delivered' => 3, 'hard_bounce' => 4, 'sender_rejected' => 4];
                $currentRank = $rank[$recipient->delivery_status] ?? 0;
                $newRank = $rank[$status] ?? 0;
                if ($newRank > $currentRank || ($newRank === $currentRank && (! $recipient->last_provider_event_at || $occurred->gte($recipient->last_provider_event_at)))) {
                    $recipient->update(['delivery_status' => $status, 'last_provider_event_at' => $occurred]);
                }
            }
            $reason = match ($type) {
                'permanent_recipient_failure' => 'hard_bounce',
                'complaint' => 'complaint',
                'unsubscribe' => 'unsubscribed',
                'objection' => 'objection',
                default => null,
            };
            if ($reason) {
                $feedbackType = in_array($type, ['unsubscribe', 'complaint', 'objection'], true) ? $type : null;
                $contact = $recipient->contact_id
                    ? Contact::where('organisation_id', $organisationId)->find($recipient->contact_id)
                    : null;
                if ($contact) {
                    app(EligibilityService::class)->suppress($contact, $reason, 'Authenticated SMTP relay feedback.', $feedbackType);
                } else {
                    Suppression::firstOrCreate(['organisation_id' => $organisationId, 'email' => strtolower(trim($recipient->email))], ['reason' => $reason, 'evidence' => 'Authenticated SMTP relay feedback.']);
                }
                if (! $contact && $feedbackType) {
                    app(BiFeedbackOutboxService::class)->enqueue($organisationId, $recipient->email, $feedbackType, $occurred);
                }
            }
        });
    }
}
