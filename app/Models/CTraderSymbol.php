<?php

namespace App\Models;

use Database\Factories\CTraderSymbolFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CTraderSymbol extends Model
{
    /** @use HasFactory<CTraderSymbolFactory> */
    use HasFactory;

    protected $table = 'ctrader_symbols';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'digits' => 'integer',
            'lot_size' => 'integer',
            'min_volume' => 'integer',
            'max_volume' => 'integer',
            'step_volume' => 'integer',
            'details_at' => 'immutable_datetime',
        ];
    }
}
