<?php

namespace App\Models\WorkSubstitution;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkSubstitutionPlan extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_RETURNED = 'returned';
    public const STATUS_CANCELLED = 'cancelled';

    public const STAGE_PREPARED = 'prepared';
    public const STAGE_APPROVED = 'approved';

    protected $fillable = [
        'teacher_id', 'school_year_id', 'reason', 'status',
        'approver_user_id', 'approver_position',
        'submitted_at', 'approved_by_id', 'approved_at',
        'returned_by_id', 'returned_at', 'returned_reason', 'cancelled_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'returned_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function periods(): HasMany
    {
        return $this->hasMany(WorkSubstitutionPlanPeriod::class, 'plan_id')->orderBy('date')->orderBy('start_time');
    }

    /** Draft or returned plans are still the teacher's to edit. */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_RETURNED], true);
    }
}
