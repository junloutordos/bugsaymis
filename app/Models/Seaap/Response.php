<?php

namespace App\Models\Seaap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** An anonymous set of answers. */
class Response extends Model
{
    protected $table = 'seaap_responses';

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['period_id', 'alp_program_cycle_id', 'adviser_id', 'answers', 'strengths', 'suggestions', 'strengths_hidden', 'suggestions_hidden'];

    protected $casts = ['answers' => 'array', 'strengths_hidden' => 'boolean', 'suggestions_hidden' => 'boolean'];

    protected static function booted(): void
    {
        // Version 4 on purpose: Laravel's ordered UUIDs would put the rows back in submission order.
        static::creating(fn (self $response) => $response->id = (string) Str::uuid());
    }
}
