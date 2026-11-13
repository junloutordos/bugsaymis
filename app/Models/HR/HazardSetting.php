<?php

namespace App\Models\HR;

use App\Models\Committee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Single-row settings for the Hazard Pay module. */
class HazardSetting extends Model
{
    protected $table = 'hazard_settings';

    protected $fillable = ['committee_id', 'updated_by'];

    public static function current(): self
    {
        return static::query()->first() ?? new static();
    }

    public function committee(): BelongsTo
    {
        return $this->belongsTo(Committee::class);
    }
}
