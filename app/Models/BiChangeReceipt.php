<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiChangeReceipt extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['applied_at' => 'datetime'];
    }
}
