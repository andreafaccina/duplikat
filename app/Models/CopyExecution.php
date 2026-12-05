<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CopyExecution extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['dispatch_generation' => 1];

    protected function casts(): array
    {
        return ['dispatch_generation' => 'integer'];
    }

    public function event()
    {
        return $this->belongsTo(TradeEvent::class, 'trade_event_id');
    }

    public function rule()
    {
        return $this->belongsTo(CopyRule::class, 'copy_rule_id');
    }
}
