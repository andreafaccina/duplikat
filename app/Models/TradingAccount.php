<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TradingAccount extends Model
{
    protected $guarded = ['id', 'config_version', 'economic_snapshot'];

    protected $attributes = ['config_version' => 0];

    protected function casts(): array
    {
        return ['max_open_positions' => 'integer', 'max_symbol_exposure_micros' => 'integer', 'config_version' => 'integer',
            'risk_limits' => 'array', 'economic_snapshot' => 'array'];
    }
}
