<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\BillingUsagePeriodFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingUsagePeriod extends Model
{
    /** @use HasFactory<BillingUsagePeriodFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    public function setPeriodStartAttribute(string|DateTimeInterface $value): void
    {
        $this->attributes['period_start'] = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : CarbonImmutable::parse($value)->toDateString();
    }

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_date',
            'reserved_count' => 'integer',
            'consumed_count' => 'integer',
        ];
    }
}
