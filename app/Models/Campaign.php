<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Campaign extends Model
{
    public const PACING_BATCH_SIZES = [50, 100, 250, 500, 1000, 2000, 2500, 3000, 5000, 7500, 10000, 20000];

    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['queue_summary_emails' => 'array', 'queue_completion_notifications' => 'boolean', 'queue_daily_summary' => 'boolean', 'snapshot' => 'array', 'single_wave_only' => 'boolean', 'pacing_auto_growth' => 'boolean', 'live_authorised_at' => 'datetime', 'open_tracking' => 'boolean', 'click_tracking' => 'boolean', 'scheduled_at' => 'datetime', 'completed_at' => 'datetime', 'recipient_snapshot_started_at' => 'datetime', 'recipient_snapshot_finished_at' => 'datetime', 'pacing_next_batch_at' => 'datetime'];
    }

    public function recipients()
    {
        return $this->hasMany(CampaignRecipient::class);
    }
}
