<?php

namespace App\Models;

use Database\Factories\OperationalAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperationalAlert extends Model
{
    /** @use HasFactory<OperationalAlertFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['fingerprint', 'email_queued_at'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['entity_id' => 'integer', 'issue_count' => 'integer', 'generation' => 'integer',
            'first_seen_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime', 'email_queued_at' => 'immutable_datetime'];
    }
}
