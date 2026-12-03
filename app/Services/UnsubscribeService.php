<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryEvent;
use App\Models\Suppression;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class UnsubscribeService
{
    public function token(Contact $contact, ?CampaignRecipient $recipient = null): string
    {
        return rtrim(strtr(base64_encode(Crypt::encryptString(json_encode(['recipient_id' => $recipient?->id, 'organisation_id' => $contact->organisation_id, 'contact_id' => $contact->id, 'email' => $contact->email], JSON_THROW_ON_ERROR))), '+/', '-_'), '=');
    }

    public function url(Contact $contact, ?CampaignRecipient $recipient = null): string
    {
        return URL::signedRoute('unsubscribe.show', ['token' => $this->token($contact, $recipient)], absolute: false);
    }

    public function oneClickUrl(Contact $contact, ?CampaignRecipient $recipient = null): string
    {
        return URL::signedRoute('unsubscribe.oneclick', ['token' => $this->token($contact, $recipient)], absolute: false);
    }

    public function urlForRecipient(CampaignRecipient $recipient): string
    {
        return URL::signedRoute('unsubscribe.show', ['token' => $this->tokenForRecipient($recipient)], absolute: false);
    }

    public function oneClickUrlForRecipient(CampaignRecipient $recipient): string
    {
        return URL::signedRoute('unsubscribe.oneclick', ['token' => $this->tokenForRecipient($recipient)], absolute: false);
    }

    public function tokenForRecipient(CampaignRecipient $recipient): string
    {
        return rtrim(strtr(base64_encode(Crypt::encryptString(json_encode(['recipient_id' => $recipient->id, 'organisation_id' => $recipient->organisation_id, 'contact_id' => $recipient->contact_id, 'email' => $recipient->email], JSON_THROW_ON_ERROR))), '+/', '-_'), '=');
    }

    public function contact(string $token): Contact
    {
        $d = $this->tokenData($token);

        return Contact::where('organisation_id', $d['organisation_id'])->where('email', $d['email'])->findOrFail($d['contact_id']);
    }

    public function validateToken(string $token): void
    {
        $data = $this->tokenData($token);
        $validRecipient = ! empty($data['recipient_id']) && CampaignRecipient::where('organisation_id', $data['organisation_id'])->where('email', $data['email'])->whereKey($data['recipient_id'])->exists();
        $validContact = ! empty($data['contact_id']) && Contact::where('organisation_id', $data['organisation_id'])->where('email', $data['email'])->whereKey($data['contact_id'])->exists();
        abort_unless($validRecipient || $validContact, 404);
    }

    private function tokenData(string $token): array
    {
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);
        abort_if($decoded === false, 404);
        $data = json_decode(Crypt::decryptString($decoded), true, 512, JSON_THROW_ON_ERROR);
        abort_unless(is_array($data) && filter_var($data['email'] ?? null, FILTER_VALIDATE_EMAIL), 404);

        return $data;
    }

    public function apply(string $token): void
    {
        $data = $this->tokenData($token);
        DB::transaction(function () use ($data) {
            $organisationId = (int) ($data['organisation_id'] ?? 0);
            $email = strtolower(trim((string) ($data['email'] ?? '')));
            abort_if($organisationId < 1 || ! filter_var($email, FILTER_VALIDATE_EMAIL), 404);
            $r = null;
            if (! empty($data['recipient_id'])) {
                $r = CampaignRecipient::where('organisation_id', $organisationId)->where('email', $data['email'])->findOrFail($data['recipient_id']);
            }
            $contact = ! empty($data['contact_id']) ? Contact::where('organisation_id', $organisationId)->where('email', $data['email'])->find($data['contact_id']) : null;
            if (! $contact && ! $r) {
                abort(404);
            }
            if ($contact) {
                $suppressionCreated = app(EligibilityService::class)->suppress($contact, 'unsubscribed', 'Recipient unsubscribe confirmation.');
            } else {
                $suppression = Suppression::firstOrCreate(['organisation_id' => $organisationId, 'email' => $email], ['reason' => 'unsubscribed', 'evidence' => 'Recipient unsubscribe confirmation.']);
                $suppressionCreated = $suppression->wasRecentlyCreated;
                AuditLog::record('recipient.suppressed', $organisationId, ['reason' => 'unsubscribed', 'source' => 'recipient_confirmation']);
            }
            if ($r) {
                $campaign = Campaign::where('organisation_id', $organisationId)->findOrFail($r->campaign_id);
                $mode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
                $live = in_array($mode, ['sendgrid_live', 'smtp_live'], true);
                $event = DeliveryEvent::firstOrCreate(['event_key' => 'dispatch-unsubscribe-'.$r->id], ['organisation_id' => $r->organisation_id, 'campaign_id' => $r->campaign_id, 'campaign_recipient_id' => $r->id, 'type' => 'unsubscribe', 'provider' => $campaign->snapshot['provider'] ?? ($mode === 'smtp_live' ? 'smtp' : ($live ? 'sendgrid' : 'simulation')), 'simulated' => ! $live, 'occurred_at' => now(), 'metadata' => ['source' => 'dispatch_confirmation']]);
                if ($event->wasRecentlyCreated) {
                    app(BiFeedbackOutboxService::class)->enqueue($organisationId, $email, 'unsubscribe', now());
                }
            } elseif ($suppressionCreated) {
                app(BiFeedbackOutboxService::class)->enqueue($organisationId, $email, 'unsubscribe', now());
            }
        });
    }
}
