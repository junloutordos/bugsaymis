<?php

namespace App\Models\IHeat;

use Illuminate\Database\Eloquent\Model;

/** One immutable version of the iHEAT rubric (weights, option texts, checklist). */
class Rubric extends Model
{
    protected $table = 'iheat_rubrics';

    protected $fillable = ['version', 'data', 'created_by'];

    protected $casts = ['data' => 'array'];

    public static function latestVersion(): self
    {
        return static::query()->orderByDesc('version')->firstOrFail();
    }
}
