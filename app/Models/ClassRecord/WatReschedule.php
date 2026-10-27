<?php

namespace App\Models\ClassRecord;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A subject teacher's request to move one plotted assessment date to a later date. The date only
 * changes once the Homeroom Coordinator accepts; see WatRescheduleService.
 */
class WatReschedule extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    public const REASONS = [
        'suspension' => 'Class suspension / weather',
        'teacher_absence' => 'Teacher absence or official business',
        'school_activity' => 'School activity conflict',
        'reteach' => 'Students need more time / re-teaching',
        'other' => 'Other',
    ];

    protected $table = 'wat_reschedules';

    // All writes go through WatRescheduleService.
    protected $guarded = [];

    protected $casts = [
        'from_date' => 'date:Y-m-d',
        'to_date' => 'date:Y-m-d',
        'from_week' => 'date:Y-m-d',
        'to_week' => 'date:Y-m-d',
        'announced' => 'boolean',
        'decided_at' => 'datetime',
        'students_requested_at' => 'datetime',
        'students_confirmed_at' => 'datetime',
        'students_declined_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason_code] ?? 'Other';
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(ClassRecordAssessment::class, 'class_record_assessment_id');
    }

    public function classRecord(): BelongsTo
    {
        return $this->belongsTo(ClassRecord::class, 'class_record_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_id');
    }

    /** Signed weeks this reschedule touched (each needs a regenerated, re-signed WAT). */
    public function reviews(): BelongsToMany
    {
        return $this->belongsToMany(WatReview::class, 'wat_reschedule_reviews', 'wat_reschedule_id', 'wat_review_id')
            ->withPivot('covered_cycle')->withTimestamps();
    }
}
