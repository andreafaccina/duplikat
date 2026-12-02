<?php

namespace App\Models;

use Database\Factories\TerminalLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TerminalLink extends Model
{
    /** @use HasFactory<TerminalLinkFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'session_id', 'last_request_hash', 'last_response'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(TradingAccount::class, 'trading_account_id');
    }

    public function snapshot(): HasOne
    {
        return $this->hasOne(TerminalSnapshot::class);
    }

    protected function casts(): array
    {
        return ['last_sequence' => 'integer', 'last_seen_at' => 'immutable_datetime', 'lease_expires_at' => 'immutable_datetime'];
    }
}
