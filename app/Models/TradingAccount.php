<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TradingAccount extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['max_open_positions' => 'integer'];
    }
}
