<?php

namespace App\Models;

use Database\Factories\BillingInvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingInvoice extends Model
{
    /** @use HasFactory<BillingInvoiceFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount_paid' => 'integer',
            'paid_at' => 'immutable_datetime',
        ];
    }
}
