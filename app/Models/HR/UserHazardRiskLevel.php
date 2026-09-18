<?php

namespace App\Models\HR;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Append-only DOST hazard-risk-level certification history per employee.
 * Rows are never edited or deleted — a reclassification inserts a new row
 * and closes the previously open one, so a report generated for a past
 * period always resolves against what was certified AT THAT TIME, even if
 * the employee is later reclassified.
 */
class UserHazardRiskLevel extends Model
{
    protected $table = 'user_hazard_risk_levels';

    protected $fillable = [
        'user_id',
        'risk_level',
        'effective_date',
        'end_date',
        'certificate_reference',
        'certified_date',
        'remarks',
        'created_by',
    ];

    protected $casts = [
        'effective_date' => 'date:Y-m-d',
        'end_date'       => 'date:Y-m-d',
        'certified_date' => 'date:Y-m-d',
    ];

    const LOW               = 'low';
    const HIGH              = 'high';
    const FOR_CERTIFICATION = 'for_certification';

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model) {
            $model->created_by ??= Auth::id();

            // Certifications must be recorded in strictly increasing
            // effective_date order per employee — this is what guarantees
            // the "close the open row" step below can never produce an
            // inverted interval (end_date before its own effective_date),
            // which would silently drop that certification out of every
            // future scopeEffectiveOn() lookup.
            $latestEffectiveDate = static::where('user_id', $model->user_id)->max('effective_date');
            if ($latestEffectiveDate && Carbon::parse($model->effective_date)->lte(Carbon::parse($latestEffectiveDate))) {
                throw new InvalidArgumentException(
                    "New certification must take effect after the most recent one on file ({$latestEffectiveDate})."
                );
            }

            // Close whatever certification was previously open for this
            // employee — the day before the new one takes effect.
            static::where('user_id', $model->user_id)
                ->whereNull('end_date')
                ->update([
                    'end_date' => Carbon::parse($model->effective_date)->subDay()->format('Y-m-d'),
                ]);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeEffectiveOn($query, string $date)
    {
        return $query
            ->where('effective_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $date));
    }
}
