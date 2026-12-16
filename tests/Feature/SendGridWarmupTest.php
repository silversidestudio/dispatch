<?php

use App\Delivery\DeliveryMessage;
use App\Delivery\SendGridDeliveryProvider;
use App\Exceptions\WarmupSubmissionBlocked;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\DeliveryAttempt;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\SendingIdentity;
use App\Models\User;
use App\Services\SendGridWarmupGuard;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

function warmupOrganisation(int $rampAgeDays = 0): Organisation
{
    $user = User::factory()->create();
    $organisation = Organisation::create(['name' => 'Warm-up test workspace']);
    $organisation->members()->attach($user->id, ['role' => 'owner']);
    $organisation->forceFill([
        'postal_address' => '1 Example Street, London',
        'sendgrid_account_started_at' => now()->subDays(35)->toDateString(),
        'sendgrid_warmup_ip_type' => 'shared',
        'sendgrid_warmup_started_at' => $rampAgeDays ? now()->subDays($rampAgeDays) : null,
        'sendgrid_api_key' => 'test-company-key',
    ])->save();

    return $organisation;
}

it('fails closed until the platform confirms the SendGrid IP type', function () {
    Http::fake();
    config(['dispatch.pilot.enabled' => false, 'dispatch.sendgrid.enabled' => true, 'dispatch.sendgrid.live_enabled' => true]);
    $organisation = Organisation::create(['name' => 'Unconfigured workspace']);
    $organisation->forceFill(['sendgrid_api_key' => 'test-company-key'])->save();
    $message = new DeliveryMessage('warmup-test-correlation', 'to@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());

    expect(fn () => app(SendGridDeliveryProvider::class)->submit($message, 1))->toThrow(WarmupSubmissionBlocked::class, 'warmup_configuration_missing');
    Http::assertNothingSent();
});

it('automatically limits the editor and rejects a batch above the current warm-up stage', function () {
    $user = User::factory()->create();
    $organisation = Organisation::create(['name' => 'Limited workspace']);
    $organisation->members()->attach($user->id, ['role' => 'owner']);
    $organisation->forceFill([
        'sendgrid_account_started_at' => now()->subDays(35)->toDateString(),
        'sendgrid_warmup_ip_type' => 'shared',
        'sendgrid_warmup_started_at' => now()->subDays(21),
        'sendgrid_warmup_stage_index' => 3,
        'sendgrid_health_checked_at' => now(),
    ])->save();
    $identity = SendingIdentity::create(['organisation_id' => $organisation->id, 'name' => 'Sender', 'email' => 'sender@example.test', 'domain' => 'example.test']);
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Audience']);

    $this->actingAs($user)->get("/organisations/$organisation->id/campaigns/create")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sendGridWarmup.daily_limit', 500)
            ->where('sendGridWarmup.allowed_batch_sizes', [50, 100, 250, 500]));

    $payload = [
        'delivery_mode' => 'sendgrid_live',
        'pacing_batch_size' => 1000,
        'name' => 'Test campaign',
        'subject' => 'Test subject',
        'sending_identity_id' => $identity->id,
        'audience_type' => 'list',
        'audience_id' => $list->id,
        'html' => '<p>Message {{sender_address}} <a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
        'text_body' => 'Message {{sender_address}} {{unsubscribe_url}}',
    ];
    $this->post("/organisations/$organisation->id/campaigns", $payload)->assertSessionHasErrors('pacing_batch_size');
});

it('lets only platform administrators configure warm-up metadata and pause state', function () {
    $organisation = warmupOrganisation();
    $member = $organisation->members()->first();

    $this->actingAs($member)->patch("/platform/companies/$organisation->id/sendgrid-warmup", [
        'account_started_at' => now()->subDays(20)->toDateString(),
        'warmup_started_at' => '',
        'ip_type' => 'dedicated',
        'native_ip_warmup_confirmed' => true,
        'paused' => false,
        'pause_reason' => '',
    ])->assertForbidden();

    $admin = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($admin)->patch("/platform/companies/$organisation->id/sendgrid-warmup", [
        'account_started_at' => now()->subDays(20)->toDateString(),
        'warmup_started_at' => '',
        'ip_type' => 'dedicated',
        'native_ip_warmup_confirmed' => true,
        'paused' => false,
        'pause_reason' => '',
    ])->assertRedirect();

    expect($organisation->fresh()->sendgrid_warmup_ip_type)->toBe('dedicated')
        ->and($organisation->fresh()->sendgrid_native_warmup_confirmed_at)->not->toBeNull()
        ->and($organisation->fresh()->sendgrid_warmup_started_at)->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['organisation_id' => $organisation->id, 'action' => 'platform.sendgrid_warmup_updated']);
});

it('requires SendGrid native warm-up confirmation for dedicated IP accounts', function () {
    Http::fake();
    config(['dispatch.pilot.enabled' => false, 'dispatch.sendgrid.enabled' => true, 'dispatch.sendgrid.live_enabled' => true]);
    $organisation = warmupOrganisation();
    $organisation->forceFill(['sendgrid_warmup_ip_type' => 'dedicated'])->save();
    $message = new DeliveryMessage('dedicated-no-native-warmup', 'one@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());

    expect(fn () => app(SendGridDeliveryProvider::class)->submit($message, 1))->toThrow(WarmupSubmissionBlocked::class, 'warmup_configuration_missing');
    Http::assertNothingSent();
});

it('enforces a shared daily reservation across campaigns while keeping each organisation separate', function () {
    Http::fake(['https://api.sendgrid.com/v3/mail/send' => Http::response([], 202, ['X-Message-Id' => 'sg-message'])]);
    config([
        'dispatch.pilot.enabled' => false,
        'dispatch.sendgrid.enabled' => true,
        'dispatch.sendgrid.live_enabled' => true,
        'dispatch.sendgrid_warmup.stages' => [['day' => 0, 'daily_limit' => 1]],
    ]);
    $first = warmupOrganisation();
    $firstMessage = new DeliveryMessage('org-one-correlation', 'one@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $first->id, credentialFingerprint: $first->sendGridCredentialFingerprint());
    expect(app(SendGridDeliveryProvider::class)->submit($firstMessage, 1)->outcome)->toBe('accepted');
    expect(fn () => app(SendGridDeliveryProvider::class)->submit($firstMessage, 1))->toThrow(WarmupSubmissionBlocked::class, 'warmup_attempt_already_reserved');

    $second = warmupOrganisation();
    $secondMessage = new DeliveryMessage('org-two-correlation', 'two@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $second->id, credentialFingerprint: $second->sendGridCredentialFingerprint());
    expect(app(SendGridDeliveryProvider::class)->submit($secondMessage, 1)->outcome)->toBe('accepted')
        ->and(app(SendGridWarmupGuard::class)->dailyUsed($first->id))->toBe(1)
        ->and(app(SendGridWarmupGuard::class)->dailyUsed($second->id))->toBe(1);
    Http::assertSentCount(2);
});

it('stops at the daily allowance even across distinct campaign attempts', function () {
    Http::fake(['https://api.sendgrid.com/v3/mail/send' => Http::response([], 202, ['X-Message-Id' => 'sg-message'])]);
    config(['dispatch.pilot.enabled' => false, 'dispatch.sendgrid.enabled' => true, 'dispatch.sendgrid.live_enabled' => true, 'dispatch.sendgrid_warmup.stages' => [['day' => 0, 'daily_limit' => 1]]]);
    $organisation = warmupOrganisation();
    $first = new DeliveryMessage('first-correlation', 'one@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());
    $second = new DeliveryMessage('second-correlation', 'two@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());

    expect(app(SendGridDeliveryProvider::class)->submit($first, 1)->outcome)->toBe('accepted');
    expect(fn () => app(SendGridDeliveryProvider::class)->submit($second, 1))->toThrow(WarmupSubmissionBlocked::class, 'warmup_daily_limit_reached');
    Http::assertSentCount(1);
});

it('counts existing live SendGrid submissions from earlier the same day on first use', function () {
    config(['dispatch.sendgrid_warmup.stages' => [['day' => 0, 'daily_limit' => 1]]]);
    $organisation = warmupOrganisation();
    $owner = $organisation->members()->first();
    $identity = SendingIdentity::create(['organisation_id' => $organisation->id, 'name' => 'Sender', 'email' => 'sender@example.test', 'domain' => 'example.test']);
    $campaign = Campaign::create([
        'organisation_id' => $organisation->id,
        'created_by' => $owner->id,
        'name' => 'Already sent today',
        'subject' => 'An existing test',
        'html' => '<p>Message</p>',
        'text_body' => 'Message',
        'audience_type' => 'list',
        'audience_id' => 1,
        'sending_identity_id' => $identity->id,
        'status' => 'completed',
        'delivery_mode' => 'sendgrid_live',
        'snapshot' => ['delivery_mode' => 'sendgrid_live'],
    ]);
    $recipient = CampaignRecipient::create([
        'organisation_id' => $organisation->id,
        'campaign_id' => $campaign->id,
        'email' => 'previous@example.test',
        'personalisation' => [],
        'status' => 'accepted',
    ]);
    DeliveryAttempt::create([
        'organisation_id' => $organisation->id,
        'campaign_recipient_id' => $recipient->id,
        'number' => 1,
        'provider' => 'sendgrid',
        'correlation_id' => 'previous-correlation',
        'outcome' => 'accepted',
        'provider_message_id' => 'existing-provider-message',
        'started_at' => now('UTC'),
        'finished_at' => now('UTC'),
    ]);

    expect(app(SendGridWarmupGuard::class)->dailyUsed($organisation->id))->toBe(1)
        ->and(app(SendGridWarmupGuard::class)->remaining($organisation))->toBe(0);
    expect(fn () => app(SendGridWarmupGuard::class)->reserve($organisation->id, 'new-correlation'))->toThrow(WarmupSubmissionBlocked::class, 'warmup_daily_limit_reached');
});

it('starts the ramp on first submission and does not advance on elapsed time alone', function () {
    $organisation = warmupOrganisation();
    $guard = app(SendGridWarmupGuard::class);

    expect($guard->dailyLimit($organisation))->toBe(50)
        ->and($guard->summary($organisation)['warmup_started_at'])->toBeNull();

    Http::fake(['https://api.sendgrid.com/v3/mail/send' => Http::response([], 202, ['X-Message-Id' => 'sg-message'])]);
    config(['dispatch.pilot.enabled' => false, 'dispatch.sendgrid.enabled' => true, 'dispatch.sendgrid.live_enabled' => true]);
    $message = new DeliveryMessage('starts-ramp', 'one@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());
    expect(app(SendGridDeliveryProvider::class)->submit($message, 1)->outcome)->toBe('accepted');

    $organisation->refresh();
    expect($organisation->sendgrid_warmup_started_at)->not->toBeNull()
        ->and($guard->dailyLimit($organisation))->toBe(50);

    $organisation->forceFill(['sendgrid_warmup_started_at' => now()->subDays(7)])->save();
    expect($guard->dailyLimit($organisation->fresh()))->toBe(50);
});

it('holds all live SendGrid submissions while warm-up is paused', function () {
    Http::fake();
    config(['dispatch.pilot.enabled' => false, 'dispatch.sendgrid.enabled' => true, 'dispatch.sendgrid.live_enabled' => true]);
    $organisation = warmupOrganisation();
    $organisation->forceFill(['sendgrid_warmup_paused_at' => now(), 'sendgrid_warmup_pause_reason' => 'Provider account review'])->save();
    $message = new DeliveryMessage('paused-ramp', 'one@example.test', 'from@example.test', 'Subject', '<p>Content</p>', 'Content', null, false, true, organisationId: $organisation->id, credentialFingerprint: $organisation->sendGridCredentialFingerprint());

    expect(fn () => app(SendGridDeliveryProvider::class)->submit($message, 1))->toThrow(WarmupSubmissionBlocked::class, 'warmup_paused');
    Http::assertNothingSent();
});

it('freezes warm-up progression while live sending is paused', function () {
    $organisation = warmupOrganisation(14);
    $organisation->forceFill(['sendgrid_warmup_paused_at' => now(), 'sendgrid_warmup_pause_reason' => 'Review', 'sendgrid_warmup_stage_index' => 2])->save();
    $guard = app(SendGridWarmupGuard::class);

    expect($guard->dailyLimit($organisation))->toBe(250);
    $this->travel(30)->days();
    expect($guard->dailyLimit($organisation->fresh()))->toBe(250);
});
