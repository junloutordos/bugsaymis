<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class IssuanceType extends Model
{
    protected $primaryKey  = 'code';
    protected $keyType     = 'string';
    public    $incrementing = false;

    protected $fillable = ['code', 'label', 'description', 'series_padding', 'is_active', 'committee_id', 'committee_mode', 'created_by'];

    protected $casts = [
        'is_active'      => 'boolean',
        'series_padding' => 'integer',
    ];

    public function committee()
    {
        return $this->belongsTo(Committee::class);
    }

    public function seriesSettings()
    {
        return $this->hasMany(IssuanceSeriesSetting::class, 'type_code', 'code');
    }

    public static function activeLabels(): array
    {
        return Cache::remember('issuance_types_active', 300, function () {
            // Committee-owned types never appear in the campus-wide (OCD) lists.
            return static::where('is_active', true)
                ->whereNull('committee_id')
                ->orderBy('label')
                ->pluck('label', 'code')
                ->toArray();
        });
    }

    /** Every type (including inactive and committee-owned) — for displaying the label of an existing issuance. */
    public static function allLabels(): array
    {
        return Cache::remember('issuance_types_all', 300, fn () => static::orderBy('label')->pluck('label', 'code')->toArray());
    }

    /**
     * Types a committee may issue: campus-wide types OCD opened to committees (committee_mode set), plus types the
     * committee owns. The mode decides the release path: 'direct' (chair signs + releases) or 'ocd' (OCD approves).
     */
    public static function availableForCommittee(int $committeeId)
    {
        return static::where('is_active', true)
            ->where(function ($q) use ($committeeId) {
                $q->where(fn ($g) => $g->whereNull('committee_id')->whereNotNull('committee_mode'))
                  ->orWhere('committee_id', $committeeId);
            })
            ->orderBy('label')
            ->get();
    }

    public static function clearCache(): void
    {
        Cache::forget('issuance_types_active');
        Cache::forget('issuance_types_all');
    }
}
