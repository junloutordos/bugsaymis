<?php

namespace App\Models\HomeroomAttendance;

use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending Class Admission Slip item the Registrar closed WITHOUT issuing a slip
 * (typically because it was already issued manually on paper). The source attendance
 * rows carry this id in admission_slip_closure_id and the Excused/Unexcused value, so
 * every report that reads excused_status keeps working. Reopening restores them to 'n_a'.
 */
class AdmissionSlipClosure extends Model
{
    protected $table = 'admission_slip_closures';

    protected $fillable = [
        'student_id', 'section_id', 'school_year_id', 'infraction_date', 'infraction_type',
        'excused_status', 'reason_code', 'reason_other', 'remarks', 'batch',
        'closed_by', 'closed_at', 'reopened_by', 'reopened_at',
    ];

    protected $casts = [
        'student_id'      => 'integer',
        'section_id'      => 'integer',
        'school_year_id'  => 'integer',
        'infraction_date' => 'date:Y-m-d',
        'closed_at'       => 'datetime',
        'reopened_at'     => 'datetime',
    ];

    public const REASON_LABELS = [
        'manual_issued' => 'Issued manually (paper slip)',
        'others'        => 'Others',
    ];

    public function getReasonLabelAttribute(): string
    {
        if ($this->reason_code === 'others') {
            return $this->reason_other ? 'Others: '.$this->reason_other : 'Others';
        }

        return self::REASON_LABELS[$this->reason_code] ?? ucfirst(str_replace('_', ' ', (string) $this->reason_code));
    }

    public function scopeActive($query)
    {
        return $query->whereNull('reopened_at');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
