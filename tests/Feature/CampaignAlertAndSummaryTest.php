<?php

use App\Jobs\SendCampaignQueueSummary;
use App\Jobs\SendCampaignStatusEmail;
use App\Models\User;
use App\Services\CampaignQueueSummaryService;
use App\Services\InAppNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Mail;

it('queues a current health hold alert for a verified platform administrator', function () {
    Queue::fake();
    [, $organisation, $campaign] = preparedCampaign();
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $organisation->forceFill(['sendgrid_health_hold_at' => now(), 'sendgrid_health_hold_reason' => 'Review required.'])->save();
    $campaign->update(['delivery_mode' => 'sendgrid_live', 'status' => 'paused']);

    $this->actingAs($admin)->from("/platform/companies/{$organisation->id}")
        ->post("/platform/companies/{$organisation->id}/send-current-hold-alert")
        ->assertRedirect("/platform/companies/{$organisation->id}");
    $this->assertDatabaseHas('campaign_notification_outbox', [
        'organisation_id' => $organisation->id, 'campaign_id' => $campaign->id, 'user_id' => $admin->id, 'status' => 'queued',
    ]);
    Queue::assertPushed(SendCampaignStatusEmail::class);
});

it('alerts owners by default and records mail handoffs in each account inbox', function () {
    Queue::fake();
    config(['mail.default' => 'array']);
    [$creator, $organisation, $campaign] = preparedCampaign();
    $owner = User::factory()->create();
    $organisation->members()->attach($owner->id, ['role' => 'owner']);
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $organisation->refresh()->forceFill(['sendgrid_health_hold_at' => now(), 'sendgrid_health_hold_reason' => 'Review required.'])->save();
    $campaign->update(['delivery_mode' => 'sendgrid_live', 'snapshot' => ['notification_user_ids' => [$creator->id]]]);
    $service = app(InAppNotificationService::class);
    $service->campaignHealthHeld($campaign, $organisation);
    $service->campaignHealthHeld($campaign, $organisation);
    expect(DB::table('campaign_notification_outbox')->where('campaign_id', $campaign->id)->count())->toBe(3);
    $id = DB::table('campaign_notification_outbox')->where('campaign_id', $campaign->id)->where('user_id', $admin->id)->value('id');
    (new SendCampaignStatusEmail($id))->handle();
    expect(DB::table('notifications')->where('notifiable_id', $admin->id)->where('event_key', "campaign.email-sent:$id")->exists())->toBeTrue();
    $notice = DB::table('notifications')->where('notifiable_id', $admin->id)->first();
    $this->actingAs($admin)->post("/notifications/{$notice->id}/open")->assertRedirect("/platform/companies/{$organisation->id}");
});

it('sends optional group alerts and combines daily summaries across campaigns once', function () {
    Queue::fake();
    config(['mail.default' => 'array']);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-21 12:00:00', 'UTC'));
    [, $organisation, $campaign] = preparedCampaign();
    $campaign->update(['queue_summary_emails' => ['one@example.test'], 'queue_completion_notifications' => true,
        'queue_daily_summary' => true, 'snapshot' => ['delivery_mode' => 'sendgrid_live']]);
    $campaign->recipients()->create(['organisation_id' => $organisation->id, 'email' => 'recipient@example.test', 'status' => 'accepted', 'pacing_batch' => 1, 'personalisation' => []]);
    $second = $campaign->replicate();
    $second->name = 'Second campaign';
    $second->save();
    $second->recipients()->create(['organisation_id' => $organisation->id, 'email' => 'other@example.test', 'status' => 'accepted', 'pacing_batch' => 1, 'personalisation' => []]);
    $service = app(CampaignQueueSummaryService::class);
    $service->register($campaign->fresh(), 1, 1);
    $service->register($campaign->fresh(), 1, 1);
    $service->register($second->fresh(), 1, 1);
    $service->processDue();
    Queue::assertPushed(SendCampaignQueueSummary::class, 2);
    expect(DB::table('campaign_daily_summary_deliveries')->count())->toBe(0);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-22 08:59:00', 'UTC'));
    $service->processDue();
    expect(DB::table('campaign_daily_summary_deliveries')->count())->toBe(0);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-22 09:00:00', 'UTC'));
    $service->processDue();
    $service->processDue();
    expect(DB::table('campaign_daily_summary_deliveries')->count())->toBe(1);
    Queue::assertPushed(\App\Jobs\SendCampaignDailySummary::class, 1);
    $id = DB::table('campaign_daily_summary_deliveries')->value('id');
    (new \App\Jobs\SendCampaignDailySummary($id))->handle();
    (new \App\Jobs\SendCampaignDailySummary($id))->handle();
    expect(DB::table('campaign_daily_summary_deliveries')->where('id', $id)->value('attempts'))->toBe(1);
    expect(count(json_decode(DB::table('campaign_daily_summary_deliveries')->value('metrics'), true)['runs']))->toBe(2);
    $groupId = DB::table('campaign_queue_summary_deliveries')->value('id');
    (new SendCampaignQueueSummary($groupId))->handle();
    (new SendCampaignQueueSummary($groupId))->handle();
    expect(DB::table('campaign_queue_summary_deliveries')->where('id', $groupId)->value('attempts'))->toBe(1);
});

it('keeps group and daily notification options independent', function () {
    Queue::fake();
    [, $organisation, $campaign] = preparedCampaign();
    $campaign->update(['queue_summary_emails' => ['one@example.test'], 'queue_completion_notifications' => false, 'queue_daily_summary' => true]);
    $campaign->recipients()->create(['organisation_id' => $organisation->id, 'email' => 'recipient@example.test', 'status' => 'accepted', 'pacing_batch' => 1, 'personalisation' => []]);
    $service = app(CampaignQueueSummaryService::class);
    $service->register($campaign->fresh(), 1, 1);
    $service->processDue();
    expect(DB::table('campaign_queue_summary_deliveries')->count())->toBe(0);
    Queue::assertNotPushed(SendCampaignQueueSummary::class);
});

it('only notifies health recipients when the administrator opts in to a cleared hold', function () {
    Queue::fake();
    [$owner, $organisation, $campaign] = preparedCampaign();
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $campaign->update(['delivery_mode' => 'sendgrid_live', 'status' => 'paused', 'snapshot' => ['notification_user_ids' => [$owner->id]]]);
    $organisation->forceFill(['sendgrid_health_hold_at' => now(), 'sendgrid_health_hold_reason' => 'Review required.'])->save();
    $settings = ['ip_type' => 'shared', 'native_ip_warmup_confirmed' => false, 'paused' => false,
        'clear_health_hold' => true, 'health_review_note' => 'Reviewed provider feedback.'];
    $this->actingAs($admin)->patch("/platform/companies/{$organisation->id}/sendgrid-warmup", $settings)->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('campaign_notification_outbox')->where('event', 'like', 'cleared:%')->count())->toBe(0);
    $organisation->refresh()->forceFill(['sendgrid_health_hold_at' => now(), 'sendgrid_health_hold_reason' => 'Review required.'])->save();
    $this->patch("/platform/companies/{$organisation->id}/sendgrid-warmup", [...$settings, 'notify_hold_cleared' => true])->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('campaign_notification_outbox')->where('campaign_id', $campaign->id)->where('event', 'like', 'cleared:%')->count())->toBe(2);
    $outbox = DB::table('campaign_notification_outbox')->where('campaign_id', $campaign->id)->where('event', 'like', 'cleared:%')->first();
    expect($outbox->review_note)->toBe('Reviewed provider feedback.');
    config(['mail.default' => 'array']);
    Mail::shouldReceive('send')->once()->withArgs(fn ($view, $data) => str_contains(implode("\n", $data['paragraphs']), 'Administrator review note:')
        && str_contains(implode("\n", $data['paragraphs']), 'Reviewed provider feedback.'));
    (new SendCampaignStatusEmail($outbox->id))->handle();
    expect($campaign->fresh()->status)->toBe('paused');
});
