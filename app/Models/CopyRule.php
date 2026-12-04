<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CopyRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['symbols' => 'array', 'symbol_mappings' => 'array', 'enabled' => 'boolean'];
    }
}
