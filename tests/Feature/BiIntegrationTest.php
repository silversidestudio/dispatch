<?php

use App\Jobs\ImportBiListPage;
use App\Jobs\PumpCampaigns;
use App\Jobs\QueueCampaignRecipients;
use App\Jobs\SendBiSuppressionFeedback;
use App\Models\BiFeedbackOutbox;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\PlatformFeature;
use App\Models\SendingIdentity;
use App\Models\Suppression;
use App\Models\User;
use App\Services\BiApiClient;
use App\Services\BiEligibilityService;
use App\Services\BiIntegrationAccess;
use App\Services\BiListService;
use App\Services\CampaignService;
use App\Services\EligibilityService;
use App\Services\UnsubscribeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function biFixtureWorkspace(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::create(['name' => 'BI fixture workspace', 'postal_address' => '1 Fixture Way']);
    $organisation->members()->attach($user->id, ['role' => 'owner']);
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Local setup list']);
    $identity = SendingIdentity::create(['organisation_id' => $organisation->id, 'name' => 'BI Fixture', 'email' => 'sender@example.test', 'domain' => 'example.test']);
    $campaign = Campaign::create(['organisation_id' => $organisation->id, 'created_by' => $user->id, 'name' => 'BI fixture campaign', 'subject' => 'Fixture', 'html' => '<p>{{unsubscribe_url}}</p>', 'text_body' => 'Unsubscribe {{unsubscribe_url}}', 'sending_identity_id' => $identity->id, 'audience_type' => 'list', 'audience_id' => $list->id, 'status' => 'draft']);

    return [$user, $organisation, $campaign];
}

function biFixtureConfig(int $organisationId): void
{
    config(['dispatch.bi.enabled' => true, 'dispatch.bi.url' => 'https://bi.fixture.test', 'dispatch.bi.token' => 'fixture-scoped-token', 'dispatch.bi.organisation_ids' => [(string) $organisationId], 'dispatch.bi.per_minute' => 500, 'dispatch.bi.endpoints.lists' => '/api/v1/lists', 'dispatch.bi.endpoints.list_snapshot' => '/api/v1/lists/{list}/snapshot', 'dispatch.bi.endpoints.eligibility' => '/api/v1/lists/{list}/eligibility', 'dispatch.bi.endpoints.delivery_feedback' => '/api/v1/delivery-feedback', 'dispatch.bi.endpoints.suppressions' => '/api/v1/suppressions', 'dispatch.bi.endpoints.changes' => '/api/v1/changes']);
    PlatformFeature::updateOrCreate(['key' => 'business_intelligence'], ['enabled' => true]);
}

it('keeps BI disabled and organisation restricted unless both controls are enabled', function () {
    [$user, $organisation] = biFixtureWorkspace();
    Http::preventStrayRequests();
    config(['dispatch.bi.enabled' => false, 'dispatch.bi.organisation_ids' => [(string) $organisation->id]]);
    expect(app(BiIntegrationAccess::class)->allows($organisation->id))->toBeFalse();
    $this->actingAs($user)->getJson("/organisations/$organisation->id/bi/lists")->assertNotFound();
    expect(app(BiIntegrationAccess::class)->allows($organisation->id))->toBeFalse();
});

it('lets only a platform administrator enable BI after installation and tenant scope are configured', function () {
    [$owner, $organisation] = biFixtureWorkspace();
    $platformAdmin = User::factory()->create(['is_platform_admin' => true]);
    Http::preventStrayRequests();

    $this->actingAs($platformAdmin)->patch('/platform/features', ['bi_enabled' => true])->assertSessionHasErrors('bi_enabled');
    expect(app(BiIntegrationAccess::class)->allows($organisation->id))->toBeFalse();

    biFixtureConfig($organisation->id);
    $this->patch('/platform/features', ['bi_enabled' => true])->assertRedirect();
    expect(app(BiIntegrationAccess::class)->allows($organisation->id))->toBeTrue();
    expect(app(BiIntegrationAccess::class)->allows($organisation->id + 100))->toBeFalse();

    $this->patch('/platform/features', ['bi_enabled' => false])->assertRedirect();
    expect(app(BiIntegrationAccess::class)->allows($organisation->id))->toBeFalse();

    $this->actingAs($owner)->patch('/platform/features', ['bi_enabled' => true])->assertForbidden();
});

it('lists only approved BI lists through the configured bearer client', function () {
    [$user, $organisation] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    Http::preventStrayRequests();
    Http::fake(['https://bi.fixture.test/api/v1/lists*' => Http::response(file_get_contents(base_path('tests/Fixtures/bi/lists.json')), 200)]);
    $this->actingAs($user)->getJson("/organisations/$organisation->id/bi/lists")->assertOk()->assertJsonCount(1, 'lists')->assertJsonPath('lists.0.id', 'list-42');
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fixture-scoped-token') && $request->url() === 'https://bi.fixture.test/api/v1/lists?status=approved&limit=100');
});

it('resumes a paginated import without making BI contacts into Dispatch master contacts', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    Http::preventStrayRequests();
    Http::fakeSequence('https://bi.fixture.test/api/v1/lists/list-42/snapshot*')
        ->push(file_get_contents(base_path('tests/Fixtures/bi/snapshot-page-1.json')), 200)
        ->push(file_get_contents(base_path('tests/Fixtures/bi/snapshot-page-2.json')), 200);
    $import = BiListImport::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'bi_list_id' => 'list-42', 'list_name' => 'Approved sample audience', 'status' => 'processing']);
    $campaign->update(['bi_list_id' => 'list-42']);
    (new ImportBiListPage($import->id))->handle(app(BiListService::class));
    expect($import->fresh()->cursor)->toBe('page-two-fixture');
    (new ImportBiListPage($import->id))->handle(app(BiListService::class));
    expect($import->fresh()->status)->toBe('completed');
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->count())->toBe(2);
    expect(Contact::where('organisation_id', $organisation->id)->count())->toBe(0);
    expect(CampaignRecipient::where('email', 'one@example.test')->first()->contact_id)->toBeNull();
});

it('marks imported globally suppressed addresses blocked before any campaign job can send', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    Suppression::create(['organisation_id' => $organisation->id, 'email' => 'one@example.test', 'reason' => 'unsubscribed', 'evidence' => 'Fixture']);
    Http::fake(['https://bi.fixture.test/api/v1/lists/list-42/snapshot*' => Http::response(file_get_contents(base_path('tests/Fixtures/bi/snapshot-page-1.json')), 200)]);
    $import = BiListImport::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'bi_list_id' => 'list-42', 'status' => 'processing']);
    (new ImportBiListPage($import->id))->handle(app(BiListService::class));
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->where('email', 'one@example.test')->value('status'))->toBe('suppressed');
});

it('refreshes exact BI address approvals and holds expired decisions', function () {
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    $recipient = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'bi_contact_id' => 'contact-1001', 'bi_business_id' => 'business-2001', 'bi_list_id' => 'list-42', 'email' => 'one@example.test', 'personalisation' => [], 'status' => 'pending', 'bi_approval_status' => 'unknown']);
    Http::fake(['https://bi.fixture.test/api/v1/lists/list-42/eligibility' => Http::response(['decisions' => [['contact_id' => 'contact-1001', 'email' => 'one@example.test', 'approved' => true, 'expires_at' => now()->subMinute()->toIso8601String()]]], 200)]);
    app(BiEligibilityService::class)->refreshRecipient($recipient);
    expect($recipient->fresh()->bi_approval_status)->toBe('expired');
    expect($recipient->fresh()->status)->toBe('pending');
    expect(app(BiEligibilityService::class)->hasCurrentApproval($recipient->fresh()))->toBeFalse();
});

it('advances through bounded eligibility batches instead of rechecking already-current approvals', function () {
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    $recipients = collect(range(1, 101))->map(fn ($number) => CampaignRecipient::create([
        'organisation_id' => $organisation->id,
        'campaign_id' => $campaign->id,
        'contact_id' => null,
        'bi_contact_id' => 'contact-'.$number,
        'bi_business_id' => 'business-'.$number,
        'bi_list_id' => 'list-42',
        'email' => "person$number@example.test",
        'personalisation' => [],
        'status' => 'pending',
        'bi_approval_status' => 'unknown',
    ]));
    $responses = collect([$recipients->take(100), $recipients->skip(100)])->map(fn ($batch) => [
        'decisions' => $batch->map(fn ($recipient) => ['contact_id' => $recipient->bi_contact_id, 'email' => $recipient->email, 'approved' => true, 'expires_at' => now()->addHour()->toIso8601String()])->values()->all(),
    ]);
    Http::fakeSequence('https://bi.fixture.test/api/v1/lists/list-42/eligibility*')
        ->push($responses[0], 200)
        ->push($responses[1], 200);

    app(BiEligibilityService::class)->refreshPendingBatch($campaign->id, 100);
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->where('bi_approval_status', 'approved')->count())->toBe(100);
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->where('bi_approval_status', 'unknown')->count())->toBe(1);

    app(BiEligibilityService::class)->refreshPendingBatch($campaign->id, 100);
    expect(CampaignRecipient::where('campaign_id', $campaign->id)->where('bi_approval_status', 'approved')->count())->toBe(101);
    Http::assertSentCount(2);
});

it('keeps native audience processing independent of BI availability', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = preparedCampaign();
    biFixtureConfig($organisation->id);
    Http::preventStrayRequests();
    app(CampaignService::class)->ready($campaign);
    app(CampaignService::class)->schedule($campaign->fresh(), now());
    buildCampaignRecipientSnapshot($campaign);

    (new PumpCampaigns)->handle();

    Http::assertNothingSent();
    Queue::assertPushed(QueueCampaignRecipients::class);
    expect($campaign->fresh()->status)->toBe('processing');
});

it('creates a durable same-payload unsubscribe event and treats only HTTP 204 as acknowledgement', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    $campaign->update(['snapshot' => ['delivery_mode' => 'sendgrid_live', 'provider' => 'sendgrid', 'audience' => ['type' => 'bi_list', 'id' => 'list-42']]]);
    $recipient = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'bi_contact_id' => 'contact-1001', 'bi_list_id' => 'list-42', 'email' => 'one@example.test', 'personalisation' => [], 'status' => 'accepted']);
    $token = app(UnsubscribeService::class)->tokenForRecipient($recipient);
    // The public link applies the local block and queues BI feedback atomically.
    app(UnsubscribeService::class)->apply($token);
    app(UnsubscribeService::class)->apply($token);
    $outbox = BiFeedbackOutbox::sole();
    expect($outbox->payload['type'])->toBe('unsubscribe');
    expect($outbox->payload['email'])->toBe('one@example.test');
    expect($outbox->event_id)->toBe($outbox->payload['event_id']);
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/bi/suppression-feedback.json')), true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($outbox->payload))->toBe(array_keys($fixture));
    expect($outbox->payload['occurred_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    expect(Suppression::where('organisation_id', $organisation->id)->where('email', 'one@example.test')->exists())->toBeTrue();
    Http::fakeSequence('https://bi.fixture.test/api/v1/suppressions')
        ->push('', 503)
        ->push('', 204);
    (new SendBiSuppressionFeedback($outbox->id))->handle(app(BiApiClient::class));
    expect($outbox->fresh()->status)->toBe('pending');
    (new SendBiSuppressionFeedback($outbox->id))->handle(app(BiApiClient::class));
    expect($outbox->fresh()->status)->toBe('acknowledged');
    Http::assertSentCount(2);
    $sentPayloads = Http::recorded()->map(fn ($record) => $record[0]->data())->all();
    expect($sentPayloads)->toBe([$outbox->payload, $outbox->payload]);
    expect($outbox->fresh()->payload['event_id'])->toBe($outbox->event_id);
});

it('surfaces suppression feedback conflicts without changing the locally applied block', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    $campaign->update(['snapshot' => ['delivery_mode' => 'sendgrid_live', 'provider' => 'sendgrid', 'audience' => ['type' => 'bi_list', 'id' => 'list-42']]]);
    $recipient = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'bi_contact_id' => 'contact-1001', 'bi_list_id' => 'list-42', 'email' => 'one@example.test', 'personalisation' => [], 'status' => 'accepted']);
    app(UnsubscribeService::class)->apply(app(UnsubscribeService::class)->tokenForRecipient($recipient));
    $outbox = BiFeedbackOutbox::sole();
    Http::fake(['https://bi.fixture.test/api/v1/suppressions' => Http::response(['code' => 'event_id_conflict'], 409)]);

    (new SendBiSuppressionFeedback($outbox->id))->handle(app(BiApiClient::class));

    expect($outbox->fresh()->status)->toBe('conflict')
        ->and($outbox->fresh()->last_http_status)->toBe(409)
        ->and(Suppression::where('organisation_id', $organisation->id)->where('email', 'one@example.test')->exists())->toBeTrue();
});

it('applies objections and complaints locally and queues only the published BI feedback types', function () {
    Queue::fake();
    [$user, $organisation] = biFixtureWorkspace();
    biFixtureConfig($organisation->id);
    $objection = Contact::create(['organisation_id' => $organisation->id, 'email' => 'objector@example.test', 'source' => 'manual', 'status' => 'active', 'eligibility' => 'unknown']);
    $complaint = Contact::create(['organisation_id' => $organisation->id, 'email' => 'complainer@example.test', 'source' => 'manual', 'status' => 'active', 'eligibility' => 'unknown']);

    app(EligibilityService::class)->suppress($objection, 'objection', 'Requested no marketing.', 'objection');
    app(EligibilityService::class)->suppress($complaint, 'complaint', 'Provider complaint.', 'complaint');

    expect(Suppression::where('organisation_id', $organisation->id)->whereIn('email', [$objection->email, $complaint->email])->count())->toBe(2);
    expect(BiFeedbackOutbox::where('organisation_id', $organisation->id)->pluck('payload')->map(fn ($payload) => $payload['type'])->sort()->values()->all())->toBe(['complaint', 'objection']);
});
