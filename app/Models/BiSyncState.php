<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiSyncState extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_success_at' => 'datetime'];
    }
}
