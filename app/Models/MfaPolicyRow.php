<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Single-row table: the campus-wide MFA enforcement schedule. */
class MfaPolicyRow extends Model
{
    protected $table = 'mfa_policy';

    protected $fillable = ['enforce_at', 'cutover_at', 'updated_by'];

    protected function casts(): array
    {
        return ['enforce_at' => 'datetime', 'cutover_at' => 'datetime'];
    }

    public static function current(): self
    {
        return static::query()->first() ?? static::create([]);
    }
}
