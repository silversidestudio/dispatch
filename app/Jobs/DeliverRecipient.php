<?php

namespace App\Jobs;

use App\Delivery\DeliveryMessage;
use App\Delivery\SimulatedDeliveryProvider;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\Organisation;
use App\Models\Suppression;
use App\Services\BiEligibilityService;
use App\Services\BiIntegrationAccess;
use App\Services\CampaignService;
use App\Services\EligibilityService;
use App\Services\EmailContentService;
use App\Services\InAppNotificationService;
use App\Services\SendGridSubmissionService;
use App\Services\UnsubscribeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class DeliverRecipient implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $recipientId) {}

    public function backoff(): array
    {
        return [5, 15, 30];
    }

    public function handle(CampaignService $service): void
    {
        $initial = CampaignRecipient::findOrFail($this->recipientId);
        $mode = Campaign::findOrFail($initial->campaign_id)->snapshot['delivery_mode'] ?? 'simulation';
        if ($mode !== 'simulation') {
            app(SendGridSubmissionService::class)->handle($this->recipientId);

            return;
        }
        DB::transaction(function () use ($initial, $service) {
            $c = Campaign::whereKey($initial->campaign_id)->lockForUpdate()->firstOrFail();
            $r = CampaignRecipient::whereKey($initial->id)->lockForUpdate()->firstOrFail();
            if ($c->status !== 'processing' || ! in_array($r->status, ['pending', 'deferred']) || ($r->next_attempt_at && $r->next_attempt_at->isFuture())) {
                return;
            }
            if (Organisation::whereKey($c->organisation_id)->value('status') !== 'active') {
                return;
            }
            $isBi = $r->bi_contact_id !== null;
            $contact = $r->contact_id ? Contact::where('organisation_id', $c->organisation_id)->whereKey($r->contact_id)->lockForUpdate()->first() : null;
            $eligible = $isBi
                ? app(BiIntegrationAccess::class)->allows($r->organisation_id) && app(BiEligibilityService::class)->hasCurrentApproval($r)
                : $contact && $contact->email === $r->email && app(EligibilityService::class)->eligibleForAudience($contact, $c->audience_type, $c->audience_id, $c->snapshot['audience']['rules'] ?? null);
            if ($isBi && (! app(BiIntegrationAccess::class)->allows($r->organisation_id) || ! app(BiEligibilityService::class)->hasCurrentApproval($r))) {
                $r->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinute(), 'bi_approval_status' => app(BiIntegrationAccess::class)->allows($r->organisation_id) ? 'expired' : 'integration_disabled']);

                return;
            }
            if (! $eligible || Suppression::where('organisation_id', $r->organisation_id)->where('email', strtolower(trim($r->email)))->exists()) {
                $r->update(['status' => 'suppressed', 'delivery_status' => 'suppressed', 'queue_reserved_at' => null]);
                $service->event($r, 'suppressed', 'suppressed-'.$r->id);

                return;
            }
            if (config('dispatch.provider') === 'smtp' || ($c->snapshot['provider'] ?? null) !== 'simulation') {
                throw new \RuntimeException('External delivery is not authorised.');
            }
            $number = $r->attempt_count + 1;
            $unsubscribeUrl = $isBi ? app(UnsubscribeService::class)->urlForRecipient($r) : app(UnsubscribeService::class)->url($contact);
            $values = [...$r->personalisation, 'sender_name' => $c->snapshot['sender_name'], 'sender_address' => $c->snapshot['sender_address'], 'unsubscribe_url' => $c->snapshot['unsubscribe_base'].$unsubscribeUrl];
            $content = app(EmailContentService::class);
            $result = app(SimulatedDeliveryProvider::class)->submit(new DeliveryMessage('recipient-'.$r->id, $r->email, $c->snapshot['sender_email'], $c->snapshot['subject'], $content->render($c->snapshot['html'], $values), $content->personaliseText($c->snapshot['text_body'], $values), $c->snapshot['reply_to'] ?? null), $number);
            $service->event($r, 'submitted', 'submitted-'.$r->id.'-'.$number, ['attempt' => $number]);
            DeliveryAttempt::firstOrCreate(['campaign_recipient_id' => $r->id, 'number' => $number], ['organisation_id' => $r->organisation_id, 'outcome' => $result->outcome, 'provider_message_id' => $result->messageId]);
            $r->attempt_count = $number;
            $r->provider_message_id = $result->messageId;
            $r->status = $result->outcome === 'deferred' ? 'deferred' : ($result->outcome === 'accepted' ? 'accepted' : 'failed');
            $r->queue_reserved_at = null;
            $r->next_attempt_at = $result->outcome === 'deferred' ? now()->addSeconds(config('dispatch.retry_seconds')) : null;
            $r->save();
            $service->event($r, $result->outcome, 'attempt-'.$r->id.'-'.$number, ['attempt' => $number, 'provider_message_id' => $result->messageId]);
            if ($result->outcome === 'rejected') {
                app(EligibilityService::class)->suppress($contact, 'hard_bounce', 'Simulated permanent rejection.');
                $service->event($r, 'hard_bounce', 'hard-bounce-'.$r->id, ['reason' => 'Simulated permanent failure']);
            }
            if ($r->status === 'deferred') {
                self::dispatch($r->id)->delay($r->next_attempt_at)->afterCommit();
            }
        });
        $service->complete($initial->campaign_id);
    }

    public function failed(?\Throwable $e): void
    {
        $id = DB::transaction(function () {
            $initial = CampaignRecipient::find($this->recipientId);
            if (! $initial) {
                return null;
            }$c = Campaign::whereKey($initial->campaign_id)->lockForUpdate()->firstOrFail();
            $r = CampaignRecipient::whereKey($initial->id)->lockForUpdate()->first();
            if ($r->status === 'submitting') {
                DeliveryAttempt::where('campaign_recipient_id', $r->id)->where('outcome', 'submitting')->update(['outcome' => 'uncertain', 'diagnostic_code' => 'worker_interrupted']);
                $r->update(['status' => 'uncertain']);
            }
            if (in_array($r->status, ['pending', 'deferred'])) {
                $r->update(['status' => 'failed', 'queue_reserved_at' => null]);
                app(CampaignService::class)->event($r, 'failed', 'worker-failed-'.$r->id, ['reason' => 'Worker retries exhausted.']);
            } if (($c->snapshot['provider'] ?? 'simulation') !== 'simulation') {
                $c->update(['status' => 'failed']);
            }

            return $c->id;
        });
        if ($id) {
            $campaign = Campaign::find($id);
            if ($campaign?->status === 'failed') {
                app(InAppNotificationService::class)->campaignFinished($campaign);
            }
            app(CampaignService::class)->complete($id);
        }
    }
}
