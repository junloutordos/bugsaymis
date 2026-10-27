<?php

namespace App\Models\ClassRecord;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Weekly Assessment Tracker per section per week, reviewed Homeroom Coordinator → ACIDAA → CID Chief.
 * No row means "open, nobody has touched it yet".
 */
class WatReview extends Model
{
    public const STATUS_OPEN = 'open';                                // row exists, nothing has happened yet
    public const STATUS_IN_REVIEW = 'in_review';                      // coordinator posted comments; teachers revising
    public const STATUS_COORDINATOR_REVIEWED = 'coordinator_reviewed'; // teachers locked; awaiting ACIDAA
    public const STATUS_ACIDAA_REVIEWED = 'acidaa_reviewed';           // awaiting CID Chief
    public const STATUS_APPROVED = 'approved';                         // CID Chief signed — final
    public const STATUS_LEGACY = 'reviewed';                           // pre-chain single-stage review: unsigned, never locks
    public const STATUS_AMENDED = 'amended';                           // reschedule accepted: updated WAT generated, awaiting the coordinator's new signature (teachers stay locked)

    /** Teachers cannot modify the week once it reaches one of these. */
    public const LOCKED_STATUSES = [
        self::STATUS_COORDINATOR_REVIEWED, self::STATUS_ACIDAA_REVIEWED, self::STATUS_APPROVED, self::STATUS_AMENDED,
    ];

    /** Waiting on an ACIDAA / CID Chief signature. */
    public const OPEN_STATUSES = [self::STATUS_COORDINATOR_REVIEWED, self::STATUS_ACIDAA_REVIEWED];

    public const STAGE_COORDINATOR = 'wat_coordinator_review';
    public const STAGE_ACIDAA = 'wat_acidaa_review';
    public const STAGE_CID = 'wat_cid_approval';

    protected $table = 'wat_reviews';

    // Unguarded on purpose: Eloquent silently drops any column missing from $fillable on mass-assignment,
    // and this model gains stage columns over time. All writes go through WatReviewService.
    protected $guarded = [];

    protected $casts = [
        'section_id' => 'integer',
        'cycle' => 'integer',
        'week_start' => 'date:Y-m-d',
        'reviewed_at' => 'datetime',
        'coordinator_at' => 'datetime',
        'acidaa_at' => 'datetime',
        'cid_at' => 'datetime',
        'returned_at' => 'datetime',
        'revision_no' => 'integer',
        'revision_pending_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'students_schedule_snapshot' => 'array',
    ];

    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isLocked(): bool
    {
        return in_array($this->status, self::LOCKED_STATUSES, true);
    }

    /** An accepted reschedule changed this signed week; the coordinator has to generate and re-sign it. */
    public function isRevisionPending(): bool
    {
        return $this->revision_pending_at !== null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** Thursday 5:00 PM before the Monday of the week — the Homeroom Coordinator's review deadline. */
    public static function coordinatorDeadline(string|Carbon $weekStart): Carbon
    {
        return Carbon::parse($weekStart)->startOfWeek(Carbon::MONDAY)->subDays(4)->setTime(17, 0, 0);
    }

    /** Friday 12:00 NN before the Monday of the week — the ACIDAA's review deadline. */
    public static function acidaaDeadline(string|Carbon $weekStart): Carbon
    {
        return Carbon::parse($weekStart)->startOfWeek(Carbon::MONDAY)->subDays(3)->setTime(12, 0, 0);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(WatReviewComment::class)->orderBy('id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function coordinatorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_user_id');
    }

    public function acidaaUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acidaa_user_id');
    }

    public function coordinatorBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_by_id');
    }

    public function acidaaBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acidaa_by_id');
    }

    public function cidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cid_by_id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by_id');
    }
}
