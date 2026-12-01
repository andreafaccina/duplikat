<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CopyExecution extends Model
{
    protected $guarded = ['id'];

    public function event()
    {
        return $this->belongsTo(TradeEvent::class, 'trade_event_id');
    }

    public function rule()
    {
        return $this->belongsTo(CopyRule::class, 'copy_rule_id');
    }
}
