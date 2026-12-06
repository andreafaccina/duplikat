<?php

namespace App\Models;

use Database\Factories\ReportExportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportExport extends Model
{
    /** @use HasFactory<ReportExportFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['request_key', 'payload_hash', 'watermark', 'disk', 'file_key', 'generation', 'run_token', 'lease_expires_at', 'last_cleanup_at'];

    protected $attributes = ['status' => 'pending', 'generation' => 1, 'rows' => 0, 'bytes' => 0];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['filters' => 'array', 'watermark' => 'integer', 'generation' => 'integer', 'rows' => 'integer', 'bytes' => 'integer',
            'started_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime', 'last_cleanup_at' => 'immutable_datetime'];
    }
}
