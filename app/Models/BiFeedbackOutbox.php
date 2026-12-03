<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiFeedbackOutbox extends Model
{
    protected $table = 'bi_feedback_outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'next_attempt_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }
}
