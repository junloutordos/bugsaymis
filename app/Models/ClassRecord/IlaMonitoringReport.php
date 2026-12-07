<?php

namespace App\Models\ClassRecord;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ILA Monitoring Report of one class record and quarter (SWR-2026-0073):
 * Subject Teacher → Homeroom Coordinator → ACIDAA → CID Chief. No row means the teacher has not submitted yet.
 */
class IlaMonitoringReport extends Model
{
    public const STATUS_DRAFT = 'draft';                           // never submitted, or returned
    public const STATUS_AWAITING_COORDINATOR = 'awaiting_coordinator'; // teacher signed
    public const STATUS_AWAITING_ACIDAA = 'awaiting_acidaa';       // Homeroom Coordinator signed
    public const STATUS_AWAITING_CID = 'awaiting_cid';             // ACIDAA signed
    public const STATUS_APPROVED = 'approved';                     // CID Chief signed — final

    public const OPEN_STATUSES = [self::STATUS_AWAITING_COORDINATOR, self::STATUS_AWAITING_ACIDAA, self::STATUS_AWAITING_CID];

    public const STAGE_PREPARED = 'ila_report_prepared';
    public const STAGE_COORDINATOR = 'ila_report_coordinator';
    public const STAGE_ACIDAA = 'ila_report_acidaa';
    public const STAGE_CID = 'ila_report_cid';

    protected $table = 'ila_monitoring_reports';

    // Unguarded: every write goes through IlaMonitoringReportService.
    protected $guarded = [];

    protected $casts = [
        'class_record_id' => 'integer',
        'quarter' => 'integer',
        'cycle' => 'integer',
        'snapshot' => 'array',
        'prepared_at' => 'datetime',
        'coordinator_at' => 'datetime',
        'acidaa_at' => 'datetime',
        'cid_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** Submitted or approved: the quarter's ILA is frozen until a signer returns the report. */
    public function isLocked(): bool
    {
        return $this->status !== self::STATUS_DRAFT;
    }

    public function classRecord(): BelongsTo
    {
        return $this->belongsTo(ClassRecord::class);
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_id');
    }

    public function coordinatorBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_by_id');
    }

    public function acidaaBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acidaa_by_id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by_id');
    }
}
