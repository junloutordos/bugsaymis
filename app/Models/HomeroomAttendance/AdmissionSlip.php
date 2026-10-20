<?php

namespace App\Models\HomeroomAttendance;

use App\Models\FacultyLoading\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdmissionSlip extends Model
{
    protected $table = 'class_admission_slips';

    protected $fillable = [
        'student_id',
        'section_id',
        'infraction_date',
        'infraction_type',
        'excused_status',
        'unexcused_reason',
        'unexcused_reason_other',
        'reason',
        'offense_count',
        'inclusive_start_date',
        'inclusive_end_date',
        'attachment_type',
        'supporting_document_path',
        'issued_by',
        'issued_at',
        'subjects_snapshot',
        'adviser_id',
        'notified_user_ids',
        'signers',
        'signer_ids',
    ];

    protected $casts = [
        'student_id'            => 'integer',
        'section_id'            => 'integer',
        'infraction_date'       => 'date:Y-m-d',
        'inclusive_start_date'  => 'date:Y-m-d',
        'inclusive_end_date'    => 'date:Y-m-d',
        'issued_at'             => 'datetime',
        'offense_count'         => 'integer',
        'adviser_id'            => 'integer',
        'subjects_snapshot'     => 'array',
        'notified_user_ids'     => 'array',
        'signers'               => 'array',
        'signer_ids'            => 'array',
    ];

    protected $appends = ['infraction_type_label', 'offense_unit_label', 'attachment_type_label', 'unexcused_reason_label'];

    /**
     * Human-readable label per infraction_type — 'cutting' is the legacy
     * value (pre-dates the cut_class/cutting_suspected split, kept in the
     * enum only so historical rows still display correctly); 'cut_class' is
     * a direct teacher assertion (CIM 3.6/3.6.2), 'cutting_suspected' is the
     * system-detected mismatch safety net (subject Absent + homeroom
     * Present/Tardy).
     */
    public const INFRACTION_TYPE_LABELS = [
        'absence'           => 'Absence',
        'tardy'             => 'Tardy',
        'cutting'           => 'Cut Class',
        'cut_class'         => 'Cut Class',
        'cutting_suspected' => 'Cut Class (suspected)',
        'subject_absence'   => 'Absence (subject)',
        'subject_tardy'     => 'Tardy (subject)',
    ];

    /** The QMS form's offense-count unit per infraction type ("2 day/s", "15 min/s", "1 class/es"). */
    public const OFFENSE_UNIT_LABELS = [
        'absence'           => 'day/s',
        'tardy'             => 'min/s',
        'cutting'           => 'class/es',
        'cut_class'         => 'class/es',
        'cutting_suspected' => 'class/es',
        'subject_absence'   => 'class/es',
        'subject_tardy'     => 'min/s',
    ];

    public const ATTACHMENT_TYPE_LABELS = [
        'medical_certificate' => 'Medical Certificate',
        'parent_letter'       => 'Letter from parent/guardian',
    ];

    public const UNEXCUSED_REASON_LABELS = [
        'late_filing'     => 'Late Filing',
        'no_attachment'   => 'No Attachment',
        'personal_reason' => 'Personal Reason',
        'others'          => 'Others',
    ];

    public function getUnexcusedReasonLabelAttribute(): ?string
    {
        if ($this->excused_status !== 'unexcused' || ! $this->unexcused_reason) {
            return null;
        }
        if ($this->unexcused_reason === 'others') {
            return $this->unexcused_reason_other ? 'Others: '.$this->unexcused_reason_other : 'Others';
        }

        return self::UNEXCUSED_REASON_LABELS[$this->unexcused_reason] ?? null;
    }

    public function getInfractionTypeLabelAttribute(): string
    {
        return self::INFRACTION_TYPE_LABELS[$this->infraction_type] ?? ucfirst($this->infraction_type);
    }

    public function getOffenseUnitLabelAttribute(): string
    {
        return self::OFFENSE_UNIT_LABELS[$this->infraction_type] ?? '';
    }

    public function getAttachmentTypeLabelAttribute(): ?string
    {
        return $this->attachment_type ? (self::ATTACHMENT_TYPE_LABELS[$this->attachment_type] ?? null) : null;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** The homeroom adviser resolved at issue time — pre-printed on the "Noted by" line. */
    public function adviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adviser_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'admission_slip_id');
    }
}
