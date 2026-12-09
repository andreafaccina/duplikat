<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerminalNettingAllocation extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function copy(): BelongsTo
    {
        return $this->belongsTo(TerminalCopy::class, 'terminal_copy_id');
    }

    protected function casts(): array
    {
        return ['volume_micros' => 'integer', 'initial_volume_micros' => 'integer'];
    }
}
