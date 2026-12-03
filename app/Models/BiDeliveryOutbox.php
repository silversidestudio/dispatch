<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiDeliveryOutbox extends Model
{
    protected $table = 'bi_delivery_outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'next_attempt_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }
}
