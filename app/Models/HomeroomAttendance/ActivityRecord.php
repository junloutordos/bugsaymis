<?php

namespace App\Models\HomeroomAttendance;

use App\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityRecord extends Model
{
    protected $table = 'homeroom_activity_records';

    protected $fillable = [
        'homeroom_activity_log_id',
        'student_id',
        'am_status',
        'pm_status',
        'excused_status',
        'admission_slip_id',
        'admission_slip_closure_id',
        'remarks',
    ];

    protected $casts = [
        'student_id'        => 'integer',
        'admission_slip_id' => 'integer',
    ];

    public function admissionSlip(): BelongsTo
    {
        return $this->belongsTo(AdmissionSlip::class, 'admission_slip_id');
    }

    public function activityLog(): BelongsTo
    {
        return $this->belongsTo(ActivityLog::class, 'homeroom_activity_log_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    /** Whole-day status this activity implies: absent only if both sessions were missed. */
    public function getWholeDayStatusAttribute(): string
    {
        return $this->am_status === 'absent' && $this->pm_status === 'absent' ? 'absent' : 'present';
    }

    /**
     * How many of the sessions the activity actually held this student missed (0–2). The Class Admission Slip's
     * offense count for an activity absence.
     */
    public function missedSessions(?ActivityLog $log = null): int
    {
        $log ??= $this->activityLog;

        return collect(['am', 'pm'])
            ->filter(fn ($half) => $log->heldSession($half) && $this->{$half.'_status'} === 'absent')
            ->count();
    }

    /**
     * Drop suspected-cut rows for a student who was present at an activity that day (a held session they
     * attended): a subject teacher marking them Absent for a class that clashed with the activity is not
     * cutting. The query must already alias class_record_students as `crs` and class_record_attendance_dates
     * as `cad`. A teacher's direct Cut Class assertion is never filtered — only the detected mismatch.
     * LeAP Advising never counts: it is one scheduled period, not an event that clashes with classes.
     */
    public static function excludeAttended(Builder $query): Builder
    {
        return $query->whereNotExists(function ($sub) {
            $sub->select(DB::raw(1))
                ->from('homeroom_activity_records as har_act')
                ->join('homeroom_activity_logs as hal_act', 'hal_act.id', '=', 'har_act.homeroom_activity_log_id')
                ->whereColumn('har_act.student_id', 'crs.student_id')
                ->whereColumn('hal_act.activity_date', 'cad.date')
                ->where('hal_act.is_leap', false)
                ->where(fn ($held) => $held
                    ->where(fn ($am) => $am->whereIn('hal_act.session', ['whole', 'am'])->where('har_act.am_status', 'present'))
                    ->orWhere(fn ($pm) => $pm->whereIn('hal_act.session', ['whole', 'pm'])->where('har_act.pm_status', 'present')));
        });
    }
}
