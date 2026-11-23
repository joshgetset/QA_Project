<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QualityFormTemplate extends Model
{
    protected $fillable = ['settings', 'created_by'];

    protected $casts = ['settings' => 'array', 'disabled_at' => 'datetime'];

    public static function current(): ?self
    {
        $latest = self::latest('id')->first();

        return $latest?->disabled_at === null ? $latest : null;
    }
}
