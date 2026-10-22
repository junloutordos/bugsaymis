<?php

namespace App\Models\HomeroomAttendance;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "This teacher was excused from logging class attendance on this date"
 * (approved leave, cancelled class…). Waived days leave the missing count,
 * reminders and compliance rate, but stay listed in the report with the reason.
 */
class ComplianceWaiver extends Model
{
    protected $table = 'homeroom_attendance_compliance_waivers';

    protected $fillable = ['section_id', 'teacher_id', 'subject_id', 'date', 'reason', 'created_by'];

    protected $casts = [
        'section_id' => 'integer',
        'teacher_id' => 'integer',
        'subject_id' => 'integer',
        'date'       => 'date:Y-m-d',
    ];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
