<?php

namespace App\Models;

use Database\Factories\BillingRefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingRefund extends Model
{
    /** @use HasFactory<BillingRefundFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['provider_proof'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'provider_proof' => 'array', 'provider_refunded_before' => 'integer', 'submitted_at' => 'immutable_datetime', 'confirmed_at' => 'immutable_datetime'];
    }
}
