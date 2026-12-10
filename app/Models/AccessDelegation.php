<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Delegate D covers Delegator T's work in these modules, from starts_on until
 * ends_on (or until an Administrator ends it)". The delegate never becomes T:
 * they stay logged in as themselves, so audit rows and digital signatures carry
 * their own identity (signatures also record `on_behalf_of`).
 */
class AccessDelegation extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED  = 'ended';

    public const MODULE_CLASS_RECORDS      = 'class_records';
    public const MODULE_ILA                = 'ila';
    public const MODULE_WAT                = 'wat';
    public const MODULE_HOMEROOM_ATTENDANCE = 'homeroom_attendance';

    /** Whole approval authority, created only by approving a DelegationRequest (never from the manual form). */
    public const MODULE_APPROVALS = 'approvals';

    public const KIND_MODULE    = 'module';
    public const KIND_APPROVALS = 'approvals';

    /** Module key => label shown in Access Control. */
    public const MODULES = [
        self::MODULE_CLASS_RECORDS       => 'Class Records',
        self::MODULE_ILA                 => 'ILA (Individual Learning Agenda)',
        self::MODULE_WAT                 => 'Weekly Assessment Tracker',
        self::MODULE_HOMEROOM_ATTENDANCE => 'Homeroom Attendance',
    ];

    protected $fillable = [
        'delegator_id', 'delegate_id', 'modules', 'starts_on', 'ends_on', 'status', 'reason',
        'created_by', 'ended_by', 'ended_at', 'end_reason',
        'kind', 'request_id', 'so_number', 'pause_delegator',
    ];

    protected $casts = [
        'modules'   => 'array',
        'starts_on' => 'date:Y-m-d',
        'ends_on'   => 'date:Y-m-d',
        'ended_at'  => 'datetime',
        'pause_delegator' => 'boolean',
    ];

    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegator_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(DelegationRequest::class, 'request_id');
    }

    public function scopeApprovals($query)
    {
        return $query->where('kind', self::KIND_APPROVALS);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** In force on $date (default today): active, started, and not past its end date. */
    public function scopeInForce($query, ?string $date = null)
    {
        $date ??= now()->toDateString();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date));
    }

    public function isInForce(?string $date = null): bool
    {
        $date ??= now()->toDateString();

        return $this->status === self::STATUS_ACTIVE
            && $this->starts_on->toDateString() <= $date
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $date);
    }

    /** active-but-not-yet-started / in force / expired / ended */
    public function phase(?string $date = null): string
    {
        $date ??= now()->toDateString();

        if ($this->status === self::STATUS_ENDED) {
            return 'ended';
        }
        if ($this->starts_on->toDateString() > $date) {
            return 'scheduled';
        }
        if ($this->ends_on !== null && $this->ends_on->toDateString() < $date) {
            return 'expired';
        }

        return 'active';
    }
}
