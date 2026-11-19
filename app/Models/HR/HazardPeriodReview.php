<?php

namespace App\Models\HR;

use App\Models\User;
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

    protected $table = 'hazard_period_reviews';

    protected $fillable = [
        'period_from', 'period_to', 'status', 'prepared_by',
        'submitted_at', 'endorsed_at', 'snapshot', 'snapshot_at',
        'employee_review_opened_at', 'feedback_deadline', 'employee_review_closed_at',
    ];

    protected $casts = [
        'period_from'  => 'date:Y-m-d',
        'period_to'    => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'endorsed_at'  => 'datetime',
        'snapshot_at'  => 'datetime',
        'employee_review_opened_at' => 'datetime',
        'feedback_deadline' => 'date:Y-m-d',
        'employee_review_closed_at' => 'datetime',
        'snapshot'     => 'array',
    ];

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
