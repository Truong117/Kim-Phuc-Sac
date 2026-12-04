<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiCostAlertSetting extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'enabled_at' => 'immutable_datetime', 'last_checked_at' => 'immutable_datetime'];
    }
}
