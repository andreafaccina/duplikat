<?php

namespace App\Models;

use Database\Factories\CTraderPendingOrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CTraderPendingOrder extends Model
{
    /** @use HasFactory<CTraderPendingOrderFactory> */
    use HasFactory;

    protected $table = 'ctrader_pending_orders';

    protected $guarded = ['id'];

    public function copy(): BelongsTo
    {
        return $this->belongsTo(CTraderCopy::class, 'ctrader_copy_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CopyRule::class, 'copy_rule_id');
    }

    public function placeCommand(): BelongsTo
    {
        return $this->belongsTo(CTraderCommand::class, 'place_command_id');
    }

    protected function casts(): array
    {
        return ['source_order' => 'array', 'target_order' => 'array'];
    }
}
