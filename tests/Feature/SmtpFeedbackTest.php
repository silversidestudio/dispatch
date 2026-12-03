<?php

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\SendingIdentity;
use App\Models\Suppression;
use App\Models\User;
use App\Services\ProviderReadiness;
use Illuminate\Support\Str;

function smtpFixtureCampaign(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::create(['name' => 'SMTP callback fixture', 'postal_address' => '1 Fixture Way']);
    $organisation->members()->attach($user->id, ['role' => 'owner']);
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Fixture']);
    $identity = SendingIdentity::create(['organisation_id' => $organisation->id, 'name' => 'Fixture sender', 'email' => 'sender@example.test', 'domain' => 'example.test']);
    $campaign = Campaign::create(['organisation_id' => $organisation->id, 'created_by' => $user->id, 'name' => 'SMTP fixture', 'subject' => 'Fixture', 'html' => '<p>Fixture</p>', 'text_body' => 'Fixture', 'sending_identity_id' => $identity->id, 'audience_type' => 'list', 'audience_id' => $list->id, 'status' => 'processing', 'delivery_mode' => 'smtp_live', 'snapshot' => ['delivery_mode' => 'smtp_live', 'provider' => 'smtp', 'audience' => ['type' => 'list']]]);
    $recipient = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'email' => 'person@example.test', 'personalisation' => [], 'status' => 'submitting']);
    $attempt = DeliveryAttempt::create(['organisation_id' => $organisation->id, 'campaign_recipient_id' => $recipient->id, 'number' => 1, 'provider' => 'smtp', 'correlation_id' => (string) Str::uuid(), 'outcome' => 'submitting', 'provider_message_id' => '', 'started_at' => now()]);

    return [$organisation, $campaign, $recipient, $attempt];
}

function signedSmtpCallback(array $event, int $organisationId, string $secret = 'callback-secret'): array
{
    config(['dispatch.smtp.organisation_ids' => [(string) $organisationId], 'dispatch.smtp.feedback_enabled' => true, 'dispatch.smtp.webhook_secret' => $secret, 'dispatch.smtp.signature_tolerance' => 300]);
    $timestamp = (string) now()->timestamp;
    $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

    return [$body, $timestamp, $signature];
}

it('authenticates SMTP callback events and suppresses only confirmed permanent recipient failures', function () {
    [$organisation, $campaign, $recipient, $attempt] = smtpFixtureCampaign();
    config(['dispatch.smtp.enabled' => false, 'dispatch.smtp.live_enabled' => false]);
    [$body, $timestamp, $signature] = signedSmtpCallback(['event_id' => (string) Str::uuid(), 'correlation_id' => $attempt->correlation_id, 'event' => 'permanent_recipient_failure', 'email' => $recipient->email, 'response_code' => '550', 'occurred_at' => now()->toIso8601String()], $organisation->id);
    $response = $this->call('POST', "/webhooks/smtp/$organisation->id", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_DISPATCH_TIMESTAMP' => $timestamp, 'HTTP_X_DISPATCH_SIGNATURE' => $signature], $body);
    $response->assertStatus(202);
    expect(Suppression::where('organisation_id', $organisation->id)->where('email', $recipient->email)->value('reason'))->toBe('hard_bounce');
    expect(DeliveryEvent::where('campaign_id', $campaign->id)->where('type', 'hard_bounce')->count())->toBe(1);
});

it('keeps temporary and sender-policy failures from suppressing an address and deduplicates callbacks', function () {
    [$organisation, $campaign, $recipient, $attempt] = smtpFixtureCampaign();
    $event = ['event_id' => (string) Str::uuid(), 'correlation_id' => $attempt->correlation_id, 'event' => 'sender_policy_rejection', 'email' => $recipient->email, 'response_code' => '550', 'occurred_at' => now()->toIso8601String()];
    [$body, $timestamp, $signature] = signedSmtpCallback($event, $organisation->id);
    $this->call('POST', "/webhooks/smtp/$organisation->id", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_DISPATCH_TIMESTAMP' => $timestamp, 'HTTP_X_DISPATCH_SIGNATURE' => $signature], $body)->assertStatus(202);
    $this->call('POST', "/webhooks/smtp/$organisation->id", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_DISPATCH_TIMESTAMP' => $timestamp, 'HTTP_X_DISPATCH_SIGNATURE' => $signature], $body)->assertStatus(202);
    expect(Suppression::where('organisation_id', $organisation->id)->where('email', $recipient->email)->exists())->toBeFalse();
    expect(DeliveryEvent::where('campaign_id', $campaign->id)->count())->toBe(1);
});

it('rejects invalid SMTP callback signatures and keeps feature callbacks organisation-scoped', function () {
    [$organisation, $campaign, $recipient, $attempt] = smtpFixtureCampaign();
    config(['dispatch.smtp.organisation_ids' => [(string) ($organisation->id + 20)], 'dispatch.smtp.feedback_enabled' => true, 'dispatch.smtp.webhook_secret' => 'callback-secret']);
    $this->postJson("/webhooks/smtp/$organisation->id", [])->assertNotFound();
    config(['dispatch.smtp.organisation_ids' => [(string) $organisation->id]]);
    $this->call('POST', "/webhooks/smtp/$organisation->id", [], [], [], ['HTTP_X_DISPATCH_TIMESTAMP' => (string) now()->timestamp, 'HTTP_X_DISPATCH_SIGNATURE' => 'bad'], '{}')->assertUnauthorized();
});

it('fails SMTP campaign preflight closed when relay or feedback settings are missing', function () {
    [$organisation, $campaign] = smtpFixtureCampaign();
    config(['app.url' => 'https://dispatch.example.test', 'dispatch.smtp.enabled' => true, 'dispatch.smtp.live_enabled' => true, 'dispatch.smtp.organisation_ids' => [(string) $organisation->id], 'dispatch.smtp.allowed_senders' => ['sender@example.test'], 'dispatch.smtp.host' => 'smtp.example.test', 'dispatch.smtp.username' => 'fixture-user', 'dispatch.smtp.password' => 'fixture-password', 'dispatch.smtp.feedback_enabled' => false, 'dispatch.pilot.enabled' => false]);
    expect(app(ProviderReadiness::class)->errors($campaign->fresh(), true))->toContain('Signed SMTP delivery feedback is not configured for this installation.');
});
