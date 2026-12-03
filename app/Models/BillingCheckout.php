<?php

namespace App\Models;

use Database\Factories\BillingCheckoutFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingCheckout extends Model
{
    /** @use HasFactory<BillingCheckoutFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'plan_snapshot' => 'array',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
