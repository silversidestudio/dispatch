<?php

use App\Jobs\BuildCampaignRecipientSnapshot;
use App\Jobs\DeliverRecipient;
use App\Jobs\PumpCampaigns;
use App\Jobs\QueueCampaignRecipients;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\MailingList;
use App\Models\SendingIdentity;
use App\Models\User;
use App\Services\AudienceService;
use App\Services\CampaignRecipientLimit;
use App\Services\CampaignService;
use App\Services\EligibilityService;
use App\Services\EmailContentService;
use App\Services\UnsubscribeService;
use Illuminate\Support\Facades\Queue;

function preparedCampaign(): array
{
    $u = User::factory()->create();
    $o = workspaceFor($u);
    $o->forceFill(['postal_address' => '1 Example Street, London', 'sendgrid_account_started_at' => now()->subDays(90)->toDateString(), 'sendgrid_warmup_ip_type' => 'shared', 'sendgrid_warmup_started_at' => now()->subDays(90), 'sendgrid_warmup_stage_index' => 4, 'sendgrid_health_checked_at' => now()])->save();
    $l = MailingList::create(['organisation_id' => $o->id, 'name' => 'Newsletter']);
    foreach (['success@example.test', 'temporary@example.test', 'permanent@example.test', 'unknown@example.test'] as $email) {
        $c = contactFor($o, $email);
        $l->contacts()->attach($c->id);
        if (! str_starts_with($email, 'unknown')) {
            app(EligibilityService::class)->record($c, ['basis' => 'consent', 'evidence' => 'Explicit consent evidence for this company', 'method' => 'Signup', 'recorded_at' => now()]);
        }
    }
    $i = SendingIdentity::create(['organisation_id' => $o->id, 'name' => 'Example sender', 'email' => 'sender@example.test', 'domain' => 'example.test']);
    $c = Campaign::create(['organisation_id' => $o->id, 'created_by' => $u->id, 'name' => 'Campaign', 'subject' => 'News', 'html' => '<h1>Hello {{first_name}}</h1><p>{{sender_address}}</p><a href="{{unsubscribe_url}}">Unsubscribe</a>', 'text_body' => 'News. Unsubscribe: {{unsubscribe_url}}', 'sending_identity_id' => $i->id, 'audience_type' => 'list', 'audience_id' => $l->id, 'pacing_batch_size' => 1000, 'status' => 'draft']);

    return [$u, $o, $c];
}
it('requires valid preflight and transitions then freezes content and snapshots eligible recipients', function () {
    Queue::fake();
    [$u,$o,$c] = preparedCampaign();
    $u->forceFill(['is_platform_admin' => true])->save();
    $this->actingAs($u);
    $base = "/organisations/$o->id/campaigns/$c->id";
    $this->post($base.'/schedule')->assertRedirect();
    expect($c->fresh()->status)->toBe('scheduled');
    Queue::assertPushed(BuildCampaignRecipientSnapshot::class);
    expect($c->recipients()->count())->toBe(0);
    buildCampaignRecipientSnapshot($c);
    expect($c->recipients()->count())->toBe(3);
    expect($c->fresh()->excluded_count)->toBe(1);
    $this->get($base.'/edit')->assertSessionHasErrors('campaign');
    $this->post($base.'/schedule')->assertSessionHasErrors('campaign');
    expect($c->recipients()->count())->toBe(3);
});
it('builds audience snapshots in resumable batches and queues recipients in immediate bounded chunks', function () {
    Queue::fake();
    config(['dispatch.campaign_queue.snapshot_batch_size' => 2, 'dispatch.campaign_queue.enqueue_batch_size' => 2]);
    [$user, $organisation, $campaign] = preparedCampaign();
    $service = app(CampaignService::class);
    $service->ready($campaign);
    $service->schedule($campaign->fresh(), now());

    (new BuildCampaignRecipientSnapshot($campaign->id))->handle();
    expect($campaign->fresh()->recipient_snapshot_status)->toBe('building');
    expect($campaign->fresh()->recipient_snapshot_processed)->toBe(2);
    expect($campaign->recipients()->count())->toBe(2);

    buildCampaignRecipientSnapshot($campaign);
    expect($campaign->fresh()->recipient_snapshot_status)->toBe('complete');
    expect($campaign->fresh()->recipient_snapshot_processed)->toBe(4)
        ->and($campaign->fresh()->recipient_snapshot_eligible)->toBe(3)
        ->and($campaign->fresh()->excluded_count)->toBe(1);
    expect($campaign->recipients()->count())->toBe(3);

    (new PumpCampaigns)->handle();
    Queue::assertPushed(QueueCampaignRecipients::class, 1);
    Queue::assertPushed(DeliverRecipient::class, 0);

    (new QueueCampaignRecipients($campaign->id))->handle();
    expect($campaign->recipients()->whereNotNull('queue_reserved_at')->count())->toBe(2);
    expect($campaign->recipients()->whereNotNull('horizon_enqueued_at')->count())->toBe(2);
    Queue::assertPushed(DeliverRecipient::class, 2);

    (new QueueCampaignRecipients($campaign->id))->handle();
    Queue::assertPushed(DeliverRecipient::class, 3);
    expect($campaign->recipients()->whereNotNull('queue_reserved_at')->count())->toBe(3);
    expect($campaign->recipients()->whereNotNull('horizon_enqueued_at')->count())->toBe(3);

    (new QueueCampaignRecipients($campaign->id))->handle();
    Queue::assertPushed(DeliverRecipient::class, 3);
});
it('assigns live recipients to fixed-size pacing waves during the background snapshot', function () {
    Queue::fake();
    [$user, $organisation, $campaign] = preparedCampaign();
    $campaign->update([
        'status' => 'scheduled',
        'delivery_mode' => 'sendgrid_live',
        'pacing_batch_size' => 2,
        'recipient_snapshot_status' => 'building',
        'recipient_snapshot_max_contact_id' => Contact::where('organisation_id', $organisation->id)->max('id'),
        'snapshot' => [
            'delivery_mode' => 'sendgrid_live',
            'pacing' => ['batch_size' => 2, 'interval_hours' => 7],
            'audience' => ['type' => 'list', 'id' => $campaign->audience_id, 'rules' => null],
        ],
    ]);

    buildCampaignRecipientSnapshot($campaign);

    expect($campaign->recipients()->orderBy('id')->pluck('pacing_batch')->all())->toBe([1, 1, 2]);
});
it('assigns and releases simulation batches using the workspace minute interval', function () {
    Queue::fake();
    [, $organisation, $campaign] = preparedCampaign();
    $organisation->forceFill(['simulation_pacing_interval_minutes' => 5])->save();
    $campaign->update([
        'status' => 'scheduled',
        'delivery_mode' => 'simulation',
        'pacing_batch_size' => 2,
        'recipient_snapshot_status' => 'building',
        'recipient_snapshot_max_contact_id' => Contact::where('organisation_id', $organisation->id)->max('id'),
        'snapshot' => [
            'delivery_mode' => 'simulation',
            'pacing' => ['batch_size' => 2, 'interval_minutes' => 5],
            'audience' => ['type' => 'list', 'id' => $campaign->audience_id, 'rules' => null],
        ],
    ]);

    buildCampaignRecipientSnapshot($campaign);
    expect($campaign->recipients()->orderBy('id')->pluck('pacing_batch')->all())->toBe([1, 1, 2]);

    $campaign->update(['status' => 'processing', 'pacing_current_batch' => 1]);
    $campaign->recipients()->where('pacing_batch', 1)->update(['status' => 'accepted']);
    $nextBatchRecipient = $campaign->recipients()->where('pacing_batch', 2)->firstOrFail();

    (new QueueCampaignRecipients($campaign->id))->handle();
    expect($campaign->fresh()->pacing_next_batch_at->diffInSeconds(now()->addMinutes(5)))->toBeLessThanOrEqual(1)
        ->and($nextBatchRecipient->fresh()->queue_reserved_at)->toBeNull();

    $this->travel(5)->minutes();
    $this->travel(2)->seconds();
    (new QueueCampaignRecipients($campaign->id))->handle();
    expect($campaign->fresh()->pacing_current_batch)->toBe(2)
        ->and($campaign->fresh()->pacing_next_batch_at)->toBeNull()
        ->and($nextBatchRecipient->fresh()->queue_reserved_at)->not->toBeNull();
});
it('uses the configured platform interval after a live pacing wave finishes', function () {
    Queue::fake();
    config(['dispatch.campaign_queue.pacing_interval_hours' => 3]);
    [$user, $organisation, $campaign] = preparedCampaign();
    $campaign->update([
        'status' => 'processing',
        'delivery_mode' => 'sendgrid_live',
        'pacing_batch_size' => 1,
        'pacing_current_batch' => 1,
        'recipient_snapshot_status' => 'complete',
        'recipient_snapshot_eligible' => 2,
        'snapshot' => ['delivery_mode' => 'sendgrid_live', 'pacing' => ['batch_size' => 1, 'interval_hours' => 3]],
    ]);
    $current = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'email' => 'sent@example.test', 'personalisation' => [], 'status' => 'accepted', 'pacing_batch' => 1]);
    $next = CampaignRecipient::create(['organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'contact_id' => null, 'email' => 'later@example.test', 'personalisation' => [], 'status' => 'pending', 'pacing_batch' => 2]);

    (new QueueCampaignRecipients($campaign->id))->handle();
    expect(abs($campaign->fresh()->pacing_next_batch_at->diffInSeconds(now()->addHours(3), false)))->toBeLessThanOrEqual(1)
        ->and($next->fresh()->queue_reserved_at)->toBeNull();

    $this->travel(3)->hours();
    $this->travel(2)->seconds();
    (new QueueCampaignRecipients($campaign->id))->handle();
    expect($campaign->fresh()->pacing_current_batch)->toBe(2)
        ->and($campaign->fresh()->pacing_next_batch_at)->toBeNull()
        ->and($next->fresh()->queue_reserved_at)->not->toBeNull();
});
it('requires an allowed batch size for live SendGrid campaigns', function () {
    [, , $campaign] = preparedCampaign();
    $campaign->update([
        'delivery_mode' => 'sendgrid_live',
        'pacing_batch_size' => null,
        'recipient_snapshot_eligible' => 1,
        'snapshot' => ['delivery_mode' => 'sendgrid_live', 'pacing' => ['batch_size' => null]],
    ]);

    expect(app(CampaignService::class)->snapshotErrors($campaign->fresh()))
        ->toContain('Choose a SendGrid batch size before sending this campaign.');
});
it('applies the workspace recipient cap and freezes it into a scheduled campaign', function () {
    [, $organisation, $campaign] = preparedCampaign();
    config(['dispatch.max_recipients' => 65000]);
    $organisation->forceFill(['max_campaign_recipients' => 2])->save();
    $campaign->update([
        'status' => 'scheduled',
        'recipient_snapshot_status' => 'complete',
        'recipient_snapshot_eligible' => 3,
        'snapshot' => ['delivery_mode' => 'simulation', 'recipient_limit' => 2],
    ]);

    expect(app(CampaignService::class)->snapshotErrors($campaign->fresh()))
        ->toContain('This audience is over this workspace’s 2-recipient campaign limit.')
        ->and(app(CampaignRecipientLimit::class)->forCampaign($campaign->fresh()))->toBe(2);

    $organisation->forceFill(['max_campaign_recipients' => 1])->save();
    expect(app(CampaignRecipientLimit::class)->forCampaign($campaign->fresh()))->toBe(2);
});
it('schedules simulation campaigns directly without synchronously counting or pacing the audience by default', function () {
    Queue::fake();
    config(['dispatch.campaign_queue.pacing_interval_hours' => 5]);
    [$user, $organisation, $campaign] = preparedCampaign();
    $audience = Mockery::mock(AudienceService::class);
    $audience->shouldNotReceive('query');
    app()->instance(AudienceService::class, $audience);

    $service = app(CampaignService::class);
    $service->schedule($campaign->fresh(), now());

    expect($campaign->fresh()->status)->toBe('scheduled')
        ->and($campaign->fresh()->snapshot['pacing']['interval_minutes'])->toBe(0)
        ->and($campaign->fresh()->recipient_snapshot_status)->toBe('building')
        ->and($campaign->fresh()->recipient_snapshot_processed)->toBe(0)
        ->and($campaign->recipients()->count())->toBe(0);
    Queue::assertPushed(BuildCampaignRecipientSnapshot::class);
});
it('simulates successes permanent failure retries and replay without duplicate submissions', function () {
    Queue::fake();
    [$u,$o,$c] = preparedCampaign();
    $s = app(CampaignService::class);
    $s->ready($c);
    $s->schedule($c->fresh(), now());
    buildCampaignRecipientSnapshot($c);
    (new PumpCampaigns)->handle();
    foreach ($c->recipients()->get() as $r) {
        (new DeliverRecipient($r->id))->handle($s);
    }
    expect(DeliveryAttempt::count())->toBe(3);
    expect($c->recipients()->where('status', 'deferred')->count())->toBe(1);
    foreach ($c->recipients()->get() as $r) {
        (new DeliverRecipient($r->id))->handle($s);
    }expect(DeliveryAttempt::count())->toBe(3);
    $this->travel(31)->seconds();
    foreach ($c->recipients()->get() as $r) {
        (new DeliverRecipient($r->id))->handle($s);
    }
    expect(DeliveryAttempt::count())->toBe(4);
    expect($c->fresh()->status)->toBe('completed');
    expect($c->recipients()->where('status', 'accepted')->count())->toBe(2);
    expect($c->recipients()->where('status', 'failed')->count())->toBe(1);
    expect(DeliveryEvent::where('type', 'delivered')->exists())->toBeFalse();
    expect(DeliveryEvent::where('simulated', false)->exists())->toBeFalse();
});
it('rechecks suppression after snapshot and honours cancellation', function () {
    Queue::fake();
    [$u,$o,$c] = preparedCampaign();
    $s = app(CampaignService::class);
    $s->ready($c);
    $s->schedule($c->fresh(), now());
    buildCampaignRecipientSnapshot($c);
    (new PumpCampaigns)->handle();
    $r = $c->recipients()->first();
    app(EligibilityService::class)->suppress(Contact::find($r->contact_id), 'unsubscribed');
    (new DeliverRecipient($r->id))->handle($s);
    expect($r->fresh()->status)->toBe('suppressed');
    expect(DeliveryAttempt::count())->toBe(0);
    $s->cancel($c->fresh());
    foreach ($c->recipients()->get() as $r) {
        (new DeliverRecipient($r->id))->handle($s);
    }expect(DeliveryAttempt::count())->toBe(0);
});
it('isolates campaign identities templates previews and reporting from other organisations and platform administrators', function () {
    [$u,$o,$c] = preparedCampaign();
    $a = User::factory()->create();
    $a->is_platform_admin = true;
    $a->save();
    $other = workspaceFor($a);
    $this->actingAs($a)->get("/organisations/$o->id/campaigns/$c->id")->assertForbidden();
    $this->get("/organisations/$other->id/campaigns/$c->id/preview")->assertNotFound();
    $this->post("/organisations/$other->id/campaigns/$c->id/ready")->assertNotFound();
    $this->actingAs($u)->get("/organisations/$o->id/reports")->assertOk();
});
it('sanitises unsafe HTML while preserving the unsubscribe placeholder', function () {
    $html = app(EmailContentService::class)->clean('<script>alert(1)</script><img src="javascript:alert(1)" onerror="alert(1)"><a href="{{unsubscribe_url}}">Unsubscribe</a><iframe src="https://evil.test"></iframe>');
    expect($html)->not->toContain('<script', 'onerror', 'javascript:', '<iframe');
    expect($html)->toContain('{{unsubscribe_url}}');
});
it('signs opaque unsubscribe links and applies company scoped idempotent suppression', function () {
    [$u,$o,$campaign] = preparedCampaign();
    $c = Contact::where('organisation_id', $o->id)->first();
    $url = app(UnsubscribeService::class)->url($c);
    expect($url)->not->toContain($c->email);
    $this->get($url)->assertOk();
    expect(app(EligibilityService::class)->eligible($c))->toBeTrue();
    $this->post($url)->assertOk();
    $this->post($url)->assertOk();
    expect(app(EligibilityService::class)->eligible($c))->toBeFalse();
    $this->get($url.'bad')->assertForbidden();
});
it('fails closed if the simulation provider is replaced and does not process suspended companies', function () {
    Queue::fake();
    [$u,$o,$c] = preparedCampaign();
    $s = app(CampaignService::class);
    $s->ready($c);
    $s->schedule($c->fresh(), now());
    buildCampaignRecipientSnapshot($c);
    $o->status = 'suspended';
    $o->save();
    (new PumpCampaigns)->handle();
    expect($c->fresh()->status)->toBe('scheduled');
    $o->status = 'active';
    $o->save();
    (new PumpCampaigns)->handle();
    config(['dispatch.provider' => 'smtp']);
    $r = $c->recipients()->first();
    try {
        (new DeliverRecipient($r->id))->handle($s);
        $this->fail('External provider must be rejected.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('not authorised');
    }expect(DeliveryAttempt::count())->toBe(0);
});
