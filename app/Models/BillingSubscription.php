<?php

namespace App\Models;

use Database\Factories\BillingSubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingSubscription extends Model
{
    /** @use HasFactory<BillingSubscriptionFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'plan_snapshot' => 'array',
            'paid_until' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'last_event_created' => 'integer',
            'sync_version' => 'integer',
        ];
    }
}
