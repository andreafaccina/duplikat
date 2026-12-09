<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CopyRule extends Model
{
    protected $guarded = ['id', 'config_version'];

    protected $attributes = ['config_version' => 0];

    protected function casts(): array
    {
        return ['symbols' => 'array', 'symbol_mappings' => 'array', 'opening_policy' => 'array', 'risk_policy' => 'array', 'fixed_volume_micros' => 'integer', 'enabled' => 'boolean', 'config_version' => 'integer'];
    }

    public function hasValidVolumeSizing(): bool
    {
        $fixed = $this->getAttributes()['fixed_volume_micros'] ?? null;
        $value = $fixed ?? ($this->getAttributes()['multiplier_bps'] ?? null);
        $maximum = $fixed === null ? 100000 : 100000000;
        if (! is_int($value) && (! is_string($value) || preg_match('/^[1-9][0-9]{0,8}$/D', $value) !== 1)) {
            return false;
        }

        return $value > 0 && $value <= $maximum;
    }
}
