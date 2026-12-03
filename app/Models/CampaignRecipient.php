<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignRecipient extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['personalisation' => 'array', 'next_attempt_at' => 'datetime', 'queue_reserved_at' => 'datetime', 'horizon_enqueued_at' => 'datetime', 'bi_approval_checked_at' => 'datetime', 'bi_approval_expires_at' => 'datetime', 'bi_imported_at' => 'datetime', 'last_provider_event_at' => 'datetime'];
    }
}
