<?php

namespace App\Models\IHeat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** An assessment round (usually yearly), opened and closed by HR. */
class Cycle extends Model
{
    public const OPEN   = 'open';
    public const CLOSED = 'closed';

    protected $table = 'iheat_cycles';

    protected $fillable = ['name', 'opens_on', 'closes_on', 'status', 'rubric_id', 'created_by'];

    protected $casts = ['opens_on' => 'date', 'closes_on' => 'date'];

    public function rubric(): BelongsTo
    {
        return $this->belongsTo(Rubric::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }

    public function signatures(): MorphMany
    {
        return $this->morphMany(\App\Models\DigitalSignature::class, 'signable');
    }

    /** The latest open cycle, if any. */
    public static function current(): ?self
    {
        return static::query()->where('status', self::OPEN)->orderByDesc('opens_on')->orderByDesc('id')->first();
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
