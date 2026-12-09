<?php

namespace App\Models;

use Database\Factories\CopyRuleTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CopyRuleTemplate extends Model
{
    /** @use HasFactory<CopyRuleTemplateFactory> */
    use HasFactory;

    protected $guarded = ['id', 'name_key', 'settings_hash'];

    protected $hidden = ['user_id', 'name_key', 'settings_hash', 'updated_at'];

    protected function casts(): array
    {
        return ['multiplier_bps' => 'integer', 'fixed_volume_micros' => 'integer', 'symbols' => 'array', 'opening_policy' => 'array', 'risk_policy' => 'array'];
    }
}
