<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day on an approved leave where the employee nevertheless has DTR punches. HR confirms whether the
 * leave still stands (dismiss) or the date is dropped from it and its credits are given back (cancel).
 */
class LeaveAttendanceConflict extends Model
{
    protected $table = 'leave_attendance_conflicts';

    protected $fillable = [
        'leave_application_id', 'user_id', 'work_date', 'punches', 'status',
        'detected_at', 'notified_at', 'resolved_by', 'resolved_at', 'remarks',
    ];

    protected $casts = [
        'work_date'   => 'date:Y-m-d',
        'punches'     => 'array',
        'detected_at' => 'datetime',
        'notified_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function leaveApplication(): BelongsTo
    {
        return $this->belongsTo(LeaveApplication::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }
}
