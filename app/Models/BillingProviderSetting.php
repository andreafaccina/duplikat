<?php

namespace App\Models;

use Database\Factories\BillingProviderSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingProviderSetting extends Model
{
    /** @use HasFactory<BillingProviderSettingFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
