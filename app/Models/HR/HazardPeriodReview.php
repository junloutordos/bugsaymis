<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One review of the Hazard Report for an exact [period_from, period_to].
 * Draft → under_review → endorsed (or returned back to the preparer).
 * While under_review / endorsed the report is the stored snapshot.
 */
class HazardPeriodReview extends Model
{
    public const DRAFT        = 'draft';
    public const EMPLOYEE_REVIEW = 'employee_review';
    public const UNDER_REVIEW = 'under_review';
    public const RETURNED     = 'returned';
    public const ENDORSED     = 'endorsed';

    /** A period has one actual computation and may have one advance computation before it. */
    public const ACTUAL  = 'actual';
    public const ADVANCE = 'advance';

    protected $table = 'hazard_period_reviews';

    protected $fillable = [
        'period_from', 'period_to', 'basis', 'cut_off_date', 'status', 'prepared_by',
        'submitted_at', 'endorsed_at', 'snapshot', 'snapshot_at',
        'employee_review_opened_at', 'feedback_deadline', 'employee_review_closed_at',
    ];

    protected $casts = [
        'period_from'  => 'date:Y-m-d',
        'period_to'    => 'date:Y-m-d',
        'cut_off_date' => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'endorsed_at'  => 'datetime',
        'snapshot_at'  => 'datetime',
        'employee_review_opened_at' => 'datetime',
        'feedback_deadline' => 'date:Y-m-d',
        'employee_review_closed_at' => 'datetime',
        'snapshot'     => 'array',
    ];

    public function scopeForPeriod(Builder $query, string $from, string $to, string $basis = self::ACTUAL): Builder
    {
        return $query->where('period_from', $from)->where('period_to', $to)->where('basis', $basis);
    }

    public function isAdvance(): bool
    {
        return $this->basis === self::ADVANCE;
    }

    /** "Hazard Pay Dec 1 – Dec 31, 2026", marked when it is the advance computation. */
    public function reference(): string
    {
        return 'Hazard Pay '.($this->isAdvance() ? 'advance ' : '')
            .$this->period_from->format('M j').' – '.$this->period_to->format('M j, Y');
    }

    /** Query string that opens this review's pages. */
    public function routeQuery(): array
    {
        return ['date_from' => $this->period_from->toDateString(), 'date_to' => $this->period_to->toDateString()]
            + ($this->isAdvance() ? ['basis' => self::ADVANCE] : []);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function signoffs(): HasMany
    {
        return $this->hasMany(HazardReviewSignoff::class, 'review_id');
    }

    public function statements(): HasMany
    {
        return $this->hasMany(HazardEmployeeStatement::class, 'review_id');
    }

    /** Report data is frozen to the snapshot in these states. */
    public function isFrozen(): bool
    {
        return in_array($this->status, [self::UNDER_REVIEW, self::ENDORSED], true) && $this->snapshot !== null;
    }
}
