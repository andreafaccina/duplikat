<?php

namespace App\Models;

use Database\Factories\BillingMandateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingMandate extends Model
{
    /** @use HasFactory<BillingMandateFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'amount_cents' => 'integer', 'anchor_day' => 'integer', 'frequency_days' => 'integer',
            'consent_at' => 'immutable_datetime', 'agreement_expires_at' => 'immutable_datetime',
            'next_charge_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime'];
    }
}
