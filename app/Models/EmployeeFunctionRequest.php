<?php

namespace App\Models;

use App\Models\IPCRV2\IpcrV2Record;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** An employee's request to add or remove a Core/Support function on their IPCR; the rater decides it. */
class EmployeeFunctionRequest extends Model
{
    protected $table = 'employee_function_requests';

    public const ACTION_ADD = 'add';
    public const ACTION_REMOVE = 'remove';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id', 'ipcr_v2_id', 'action', 'function_type', 'label', 'output_outcome',
        'work_distribution_plan_ids', 'approved_plan_ids', 'employee_function_id', 'reason',
        'status', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected $casts = [
        'work_distribution_plan_ids' => 'array',
        'approved_plan_ids' => 'array',
        'decided_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function ipcr()
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function employeeFunction()
    {
        return $this->belongsTo(EmployeeFunction::class, 'employee_function_id');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
