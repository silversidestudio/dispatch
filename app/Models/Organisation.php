<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Organisation extends Model
{
    protected $attributes = ['status' => 'active'];

    protected $hidden = ['sendgrid_api_key', 'sendgrid_webhook_key'];

    protected $fillable = ['name', 'website', 'postal_address'];

    protected function casts(): array
    {
        return ['campaign_alert_preferences' => 'array', 'sendgrid_api_key' => 'encrypted', 'sendgrid_webhook_key' => 'encrypted', 'email_branding' => 'array', 'workspace_branding' => 'array', 'open_tracking_enabled' => 'boolean', 'click_tracking_enabled' => 'boolean', 'tracking_reviewed_at' => 'datetime', 'public_subscriptions_enabled' => 'boolean', 'max_campaign_recipients' => 'integer', 'campaign_pacing_interval_hours' => 'integer', 'simulation_pacing_interval_minutes' => 'integer', 'sendgrid_account_started_at' => 'date', 'sendgrid_native_warmup_confirmed_at' => 'datetime', 'sendgrid_warmup_started_at' => 'datetime', 'sendgrid_warmup_paused_at' => 'datetime', 'sendgrid_warmup_reviewed_at' => 'datetime', 'sendgrid_warmup_stage_index' => 'integer', 'sendgrid_warmup_stage_started_at' => 'datetime', 'sendgrid_health_checked_at' => 'datetime', 'sendgrid_health_summary' => 'array', 'sendgrid_health_hold_at' => 'datetime'];
    }

    public function sendGridCredentialFingerprint(): ?string
    {
        return $this->sendgrid_api_key ? hash_hmac('sha256', $this->sendgrid_api_key, config('app.key')) : null;
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }
}
