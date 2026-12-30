<?php

use App\Jobs\SendCampaignQueueSummary;
use App\Jobs\SendCampaignStatusEmail;
use App\Models\User;
use App\Services\CampaignQueueSummaryService;
use App\Services\InAppNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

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

it('prepares one delayed summary per released group and sends each configured address once', function () {
    Queue::fake();
    config(['mail.default' => 'array']);
    [$user, $organisation, $campaign] = preparedCampaign();
    $campaign->update(['queue_summary_emails' => ['one@example.test', 'two@example.test'], 'snapshot' => ['delivery_mode' => 'sendgrid_live']]);
    $campaign->recipients()->create(['organisation_id' => $organisation->id, 'email' => 'recipient@example.test', 'status' => 'accepted', 'pacing_batch' => 1, 'personalisation' => []]);
    $service = app(CampaignQueueSummaryService::class);
    $service->register($campaign->fresh(), 1, 1);
    $service->register($campaign->fresh(), 1, 1);
    $service->processDue();
    expect(DB::table('campaign_queue_summaries')->where('campaign_id', $campaign->id)->value('status'))->toBe('waiting');
    expect(DB::table('campaign_queue_summary_deliveries')->count())->toBe(0);
    $this->travel(24)->hours();
    $service->processDue();
    $service->processDue();
    expect(DB::table('campaign_queue_summary_deliveries')->count())->toBe(2);
    Queue::assertPushed(SendCampaignQueueSummary::class, 2);
    $id = DB::table('campaign_queue_summary_deliveries')->value('id');
    (new SendCampaignQueueSummary($id))->handle();
    (new SendCampaignQueueSummary($id))->handle();
    expect(DB::table('campaign_queue_summary_deliveries')->where('id', $id)->value('attempts'))->toBe(1);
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
    expect($campaign->fresh()->status)->toBe('paused');
});
