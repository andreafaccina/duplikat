<?php

namespace App\Models;

use Database\Factories\CTraderCopyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CTraderCopy extends Model
{
    /** @use HasFactory<CTraderCopyFactory> */
    use HasFactory;

    protected $table = 'ctrader_copies';

    protected $guarded = ['id'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CopyRule::class, 'copy_rule_id');
    }

    protected function casts(): array
    {
        return [
            'source_broker_symbol_id' => 'string',
            'target_broker_symbol_id' => 'string',
            'source_side' => 'integer',
            'master_initial_volume' => 'integer',
            'follower_initial_volume' => 'integer',
            'follower_volume' => 'integer',
        ];
    }
}
