<?php

namespace App\Models;

use Database\Factories\BillingPlanChangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingPlanChange extends Model
{
    /** @use HasFactory<BillingPlanChangeFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['previous_snapshot' => 'array', 'target_snapshot' => 'array', 'subscription_version' => 'integer',
            'quoted_total_cents' => 'integer', 'amount_due_cents' => 'integer', 'proration_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'consent_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime', 'applied_at' => 'immutable_datetime'];
    }
}
