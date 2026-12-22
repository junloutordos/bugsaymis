<?php

namespace App\Models\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class IpcrV2Record extends Model
{
    protected $table = 'ipcr_v2_records';

    public const STATUS_DIRECTOR_SIGNED = 'Director Signed';

    // Matches the column default, so a new record reports its version before it is reloaded.
    protected $attributes = ['rating_rules_version' => 1];

    protected $fillable = [
        'user_id', 'rating_period_id', 'status',
        'submitted_for_review_at', 'target_approved_at', 'submitted_for_rating_at',
        'submitted_rating_at', 'submitted_for_pmtreview_at', 'submitted_to_hr_at',
        'director_signed_at', 'director_signature',
        'final_numeric_rating', 'final_adjectival_rating',
        'remarks', 'locked_at', 'locked_by_id', 'reopened_at', 'reopened_by_id',
        'reopen_reason', 'comments_recommendations', 'rating_rules_version', 'rows_resolved_notified_at',
    ];

    protected $casts = [
        'submitted_for_review_at' => 'datetime',
        'target_approved_at' => 'datetime',
        'submitted_for_rating_at' => 'datetime',
        'submitted_rating_at' => 'datetime',
        'submitted_for_pmtreview_at' => 'datetime',
        'submitted_to_hr_at' => 'datetime',
        'director_signed_at' => 'datetime',
        'final_numeric_rating' => 'decimal:2',
        'locked_at' => 'datetime',
        'reopened_at' => 'datetime',
        'rating_rules_version' => 'integer',
    ];

    /** Row raters, not-applicable and the completeness gate apply; fixed when the record is submitted for rating. */
    public function usesRowRaters(): bool
    {
        return (int) $this->rating_rules_version >= 2;
    }

    /** The employee's accomplishments, links and self-ratings are fixed once row raters are scoring them. */
    public function entriesLocked(): bool
    {
        return $this->usesRowRaters() && ! in_array($this->status, ['New Target', 'Returned for Revision', 'Targets Approved'], true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function period()
    {
        return $this->belongsTo(IPCRRatingPeriod::class, 'rating_period_id');
    }

    public function coreItems()
    {
        return $this->hasMany(IpcrV2CoreItem::class, 'ipcr_v2_id');
    }

    public function supportItems()
    {
        return $this->hasMany(IpcrV2SupportItem::class, 'ipcr_v2_id');
    }

    public function coachingSessions()
    {
        return $this->hasMany(IpcrV2CoachingSession::class, 'ipcr_v2_id')->orderBy('meeting_date', 'desc');
    }

    public function observations()
    {
        return $this->hasMany(IpcrV2Observation::class, 'ipcr_v2_id')->orderByDesc('observed_on')->orderByDesc('id');
    }

    public function progressReports()
    {
        return $this->hasMany(IpcrV2ProgressReport::class, 'ipcr_v2_id')->orderBy('cycle_end');
    }

    public function statusLogs()
    {
        return $this->hasMany(IpcrV2StatusLog::class, 'ipcr_v2_record_id')->orderBy('created_at');
    }

    public function lockedBy()
    {
        return $this->belongsTo(User::class, 'locked_by_id');
    }

    public function reopenedBy()
    {
        return $this->belongsTo(User::class, 'reopened_by_id');
    }

    public function isFinalized(): bool
    {
        return $this->status === self::STATUS_DIRECTOR_SIGNED;
    }

    public function isPeriodClosed(): bool
    {
        return $this->period?->isClosed() === true;
    }

    public function isMutable(): bool
    {
        return ! $this->isFinalized() && ! $this->isPeriodClosed();
    }

    /** Targets can still be changed: only before they are approved, and while the record itself is open. */
    public function targetsEditable(): bool
    {
        return $this->isMutable() && in_array($this->status, ['New Target', 'For Review', 'Returned for Revision'], true);
    }
}
