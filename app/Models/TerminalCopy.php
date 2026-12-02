<?php

namespace App\Models;

use Database\Factories\TerminalCopyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerminalCopy extends Model
{
    /** @use HasFactory<TerminalCopyFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CopyRule::class, 'copy_rule_id');
    }

    protected function casts(): array
    {
        return ['source_initial_volume_micros' => 'integer', 'follower_initial_volume_micros' => 'integer', 'follower_volume_micros' => 'integer'];
    }
}
