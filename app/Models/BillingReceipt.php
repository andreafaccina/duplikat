<?php

namespace App\Models;

use Database\Factories\BillingReceiptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingReceipt extends Model
{
    /** @use HasFactory<BillingReceiptFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'paid_at' => 'immutable_datetime', 'delivery_started_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime'];
    }
}
