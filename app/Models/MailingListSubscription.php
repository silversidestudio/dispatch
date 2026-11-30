<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailingListSubscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'requested_at' => 'datetime'];
    }
}
