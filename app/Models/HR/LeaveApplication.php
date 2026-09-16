<?php

namespace App\Models\HR;

use App\Models\User;
use App\Traits\HasApprovalSnapshots;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class LeaveApplication extends Model
{
    use SoftDeletes, HasApprovalSnapshots, HasFactory;

    protected $table = 'leave_applications';

    protected $fillable = [
        'control_no',
        'user_id',
        'leave_type_id',
        'date_from',
        'date_to',
        'dates',
        'days_applied',
        'leave_details',
        'leave_details_specify',
        'reason',
        'supporting_document',
        'status',
        // Stage 1 — HR Officer (certifies leave credits)
        'hr_officer_id',
        'hr_officer_action',
        'hr_officer_at',
        'hr_officer_remarks',
        // Stage 2 — Academic Unit Head (recommends, CID teaching faculty only)
        'auh_id',
        'auh_action',
        'auh_at',
        'auh_remarks',
        // Stage 3 — Division Chief (recommends)
        'division_chief_id',
        'division_chief_action',
        'division_chief_at',
        'division_chief_remarks',
        // Stage 4 — Campus Director (final approval)
        'approved_by',
        'approval_action',
        'approved_at',
        'approval_remarks',
        'days_deducted',
        'is_without_pay',
        'source',
        // Cancellation — owner requests, Division Chief decides (or Administrator/
        // HR with hr.leave.cancel.force bypasses approval entirely)
        'cancellation_requested_by',
        'cancellation_requested_at',
        'cancellation_reason',
        'cancellation_status',
        'cancellation_decided_by',
        'cancellation_decided_at',
        'cancellation_decision_remarks',
    ];

    protected $casts = [
        'date_from'                 => 'date:Y-m-d',
        'date_to'                   => 'date:Y-m-d',
        'dates'                     => 'array',
        'days_applied'              => 'decimal:2',
        'days_deducted'             => 'decimal:2',
        'is_without_pay'            => 'boolean',
        'filed_at'                  => 'datetime',
        'hr_officer_at'             => 'datetime',
        'auh_at'                    => 'datetime',
        'division_chief_at'         => 'datetime',
        'approved_at'               => 'datetime',
        'cancellation_requested_at' => 'datetime',
        'cancellation_decided_at'   => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** Stage 1: HR Officer who certified the leave credits */
    public function hrOfficer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_officer_id');
    }

    /** Stage 2: Academic Unit Head who recommended (CID teaching faculty only) */
    public function academicUnitHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auh_id');
    }

    /** Stage 3: Division Chief who recommended */
    public function divisionChief(): BelongsTo
    {
        return $this->belongsTo(User::class, 'division_chief_id');
    }

    /** Stage 4: Campus Director who gave final approval */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function cancellationRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_requested_by');
    }

    public function cancellationDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->control_no)) {
                $year  = now()->year;
                $count = static::whereYear('filed_at', $year)->count() + 1;
                $model->control_no = sprintf('LVE-%d-%05d', $year, $count);
            }
        });
    }
}
