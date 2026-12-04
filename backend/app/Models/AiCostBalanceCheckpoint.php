<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiCostBalanceCheckpoint extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'recorded_at' => 'immutable_datetime'];
    }
}
