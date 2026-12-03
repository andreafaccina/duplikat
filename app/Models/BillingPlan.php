<?php

namespace App\Models;

use Database\Factories\BillingPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingPlan extends Model
{
    /** @use HasFactory<BillingPlanFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return $this->only(['id', 'code', 'name', 'currency', 'monthly_price_cents', 'max_copy_pairs', 'monthly_trade_limit', 'stripe_price_id', 'paypal_plan_id', 'bancasella_enabled']);
    }

    protected function casts(): array
    {
        return [
            'monthly_price_cents' => 'integer',
            'max_copy_pairs' => 'integer',
            'monthly_trade_limit' => 'integer',
            'active' => 'boolean',
            'bancasella_enabled' => 'boolean',
        ];
    }
}
