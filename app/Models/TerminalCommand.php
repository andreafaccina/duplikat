<?php

namespace App\Models;

use Database\Factories\TerminalCommandFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerminalCommand extends Model
{
    /** @use HasFactory<TerminalCommandFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    public function copy(): BelongsTo
    {
        return $this->belongsTo(TerminalCopy::class, 'terminal_copy_id');
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'magic' => 'integer', 'requested_volume_micros' => 'integer', 'before_volume_micros' => 'integer',
            'queued_at_ms' => 'integer', 'dispatched_at_ms' => 'integer', 'receipt_at_ms' => 'integer', 'confirmed_at_ms' => 'integer',
            'submitted_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
