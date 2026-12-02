<?php

namespace App\Models;

use Database\Factories\TerminalSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TerminalSnapshot extends Model
{
    /** @use HasFactory<TerminalSnapshotFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['account_state' => 'array', 'symbols' => 'array', 'positions' => 'array', 'continuity_ok' => 'boolean', 'observed_at' => 'immutable_datetime'];
    }
}
