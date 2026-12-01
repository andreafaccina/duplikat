<?php

namespace App\Models;

use Database\Factories\CTraderConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CTraderConnection extends Model
{
    /** @use HasFactory<CTraderConnectionFactory> */
    use HasFactory;

    protected $table = 'ctrader_connections';

    protected $guarded = ['id'];

    protected $hidden = ['access_token', 'refresh_token', 'lease_owner'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'last_heartbeat_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
        ];
    }
}
