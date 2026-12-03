<?php

namespace App\Models;

use Database\Factories\BillingRenewalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingRenewal extends Model
{
    /** @use HasFactory<BillingRenewalFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'due_at' => 'immutable_datetime', 'period_end' => 'immutable_datetime',
            'charge_started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
