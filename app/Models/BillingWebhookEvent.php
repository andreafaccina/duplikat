<?php

namespace App\Models;

use Database\Factories\BillingWebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingWebhookEvent extends Model
{
    /** @use HasFactory<BillingWebhookEventFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'stripe_created' => 'integer',
        ];
    }
}
