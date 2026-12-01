<?php

namespace App\Models;

use Database\Factories\CTraderCommandFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CTraderCommand extends Model
{
    /** @use HasFactory<CTraderCommandFactory> */
    use HasFactory;

    protected $table = 'ctrader_commands';

    protected $guarded = ['id'];

    public function copy(): BelongsTo
    {
        return $this->belongsTo(CTraderCopy::class, 'ctrader_copy_id');
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'requested_volume' => 'integer',
            'before_volume' => 'integer',
            'sent_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
