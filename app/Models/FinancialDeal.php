<?php

namespace App\Models;

use Database\Factories\FinancialDealFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FinancialDeal extends Model
{
    /** @use HasFactory<FinancialDealFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['content_hash'];

    protected function casts(): array
    {
        return ['occurred_at_ms' => 'integer', 'source_revision' => 'integer', 'costs_complete' => 'boolean', 'conflicted' => 'boolean'];
    }
}
