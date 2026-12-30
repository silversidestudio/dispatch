<?php

use App\Models\DeliveryEvent;
use App\Models\User;
use App\Services\SendGridWarmupHealth;

function healthFeedbackFixture(int $size, array $exceptions): array
{
    [, $organisation, $campaign] = preparedCampaign();
    for ($i = 0; $i < $size; $i++) {
        $contact = contactFor($organisation, "health{$i}@example.test");
        $recipient = $campaign->recipients()->create([
            'organisation_id' => $organisation->id, 'contact_id' => $contact->id,
            'email' => $contact->email, 'personalisation' => [], 'status' => 'accepted',
        ]);
        $event = $exceptions[$i] ?? ['type' => 'delivered', 'metadata' => []];
        DeliveryEvent::create([
            'organisation_id' => $organisation->id, 'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipient->id, 'provider' => 'sendgrid',
            'simulated' => false, 'event_key' => "sg-event-health-{$recipient->id}",
            'occurred_at' => now('UTC'), ...$event,
        ]);
    }

    return [$organisation, $campaign];
}

it('allows a small access-denied sample to continue at the current stage and clears only the reviewed hold', function () {
    $access = ['type' => 'bounce', 'metadata' => ['diagnostic' => '550 5.4.1 Recipient address rejected: Access denied.']];
    [$organisation, $campaign] = healthFeedbackFixture(50, [0 => $access, 1 => $access]);
    $health = app(SendGridWarmupHealth::class)->assess($organisation);
    expect($health['status'])->toBe('insufficient')
        ->and($health['counts']['bounces'])->toBe(0)
        ->and($health['counts']['recipient_access_rejections'])->toBe(2)
        ->and($health['warnings'])->not->toBeEmpty();
    $organisation->forceFill(['sendgrid_health_hold_at' => now(), 'sendgrid_health_hold_reason' => 'Bounces 4%.'])->save();
    $campaign->update(['status' => 'paused', 'delivery_mode' => 'sendgrid_live']);
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $this->actingAs($admin)->patch("/platform/companies/{$organisation->id}/sendgrid-warmup", [
        'ip_type' => 'shared', 'native_ip_warmup_confirmed' => false, 'paused' => false,
        'clear_health_hold' => true, 'health_review_note' => 'Reviewed the recipient access responses.',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($organisation->fresh()->sendgrid_health_hold_at)->toBeNull()
        ->and($campaign->fresh()->status)->toBe('paused');
});

it('still holds for serious failures and complaints', function () {
    $bounce = ['type' => 'bounce', 'metadata' => ['issue_code' => 'recipient_unknown']];
    [$organisation] = healthFeedbackFixture(20, array_fill(0, 3, $bounce));
    expect(app(SendGridWarmupHealth::class)->assess($organisation)['status'])->toBe('unhealthy');
    [$other] = healthFeedbackFixture(1, [['type' => 'spamreport', 'metadata' => []]]);
    expect(app(SendGridWarmupHealth::class)->assess($other)['status'])->toBe('unhealthy');
});

it('holds for widespread access rejections and warns for confirmed shared IP blocks', function () {
    $access = ['type' => 'bounce', 'metadata' => ['issue_code' => 'recipient_access_rejected']];
    [$organisation] = healthFeedbackFixture(100, array_fill(0, 10, $access));
    expect(app(SendGridWarmupHealth::class)->assess($organisation)['status'])->toBe('unhealthy');
    $block = ['type' => 'blocked', 'metadata' => ['block_category' => 'shared_ip_reputation']];
    [$other] = healthFeedbackFixture(50, [0 => $block, 1 => $block]);
    $health = app(SendGridWarmupHealth::class)->assess($other);
    expect($health['status'])->toBe('insufficient')
        ->and($health['counts']['blocked'])->toBe(0)
        ->and($health['provider_ip_warning'])->toBeTrue();
});
