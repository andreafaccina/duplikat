<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerminalNettingCommand extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function copy(): BelongsTo
    {
        return $this->belongsTo(TerminalCopy::class, 'terminal_copy_id');
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(TerminalNettingLedger::class, 'terminal_netting_ledger_id');
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'requested_volume_micros' => 'integer', 'confirmed_volume_micros' => 'integer',
            'submitted_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
