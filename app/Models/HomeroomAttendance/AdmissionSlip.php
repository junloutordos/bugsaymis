<?php

namespace App\Models\HomeroomAttendance;

use App\Models\FacultyLoading\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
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
        'corrected_at',
        'corrected_by',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected $casts = [
        'corrected_at'          => 'datetime',
        'voided_at'             => 'datetime',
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
        'flag_ceremony_absence' => 'Absence (Flag Ceremony)',
        'flag_ceremony_tardy'   => 'Tardy (Flag Ceremony)',
        'flag_retreat_absence'  => 'Absence (Flag Retreat)',
        'flag_retreat_tardy'    => 'Tardy (Flag Retreat)',
    ];

    /**
     * Flag Ceremony / Retreat infractions: slip type => [flag event_type, attendance status].
     * The single source of truth for what a flag slip resolves.
     */
    public const FLAG_INFRACTIONS = [
        'flag_ceremony_absence' => ['flag_ceremony', 'absent'],
        'flag_ceremony_tardy'   => ['flag_ceremony', 'tardy'],
        'flag_retreat_absence'  => ['flag_retreat', 'absent'],
        'flag_retreat_tardy'    => ['flag_retreat', 'tardy'],
    ];

    public const FLAG_EVENT_LABELS = ['flag_ceremony' => 'Flag Ceremony', 'flag_retreat' => 'Flag Retreat'];

    /** The slip type for a flag record (event + status), or null for a Present record. */
    public static function flagInfractionFor(string $eventType, string $status): ?string
    {
        foreach (self::FLAG_INFRACTIONS as $type => [$event, $st]) {
            if ($event === $eventType && $st === $status) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Whether a whole-day homeroom slip (absence / tardy) already covers a flag record, so the flag
     * never needs its own slip. A whole-day absence covers every flag record of the day; a whole-day
     * tardy covers the morning Flag Ceremony (absent or tardy) — the same late arrival — but not the
     * afternoon Retreat.
     */
    public static function wholeDayCoversFlag(string $wholeDayType, string $eventType): bool
    {
        return match ($wholeDayType) {
            'absence' => true,
            'tardy'   => $eventType === 'flag_ceremony',
            default   => false,
        };
    }

    /** The QMS form's offense-count unit per infraction type ("2 day/s", "15 min/s", "1 class/es"). */
    public const OFFENSE_UNIT_LABELS = [
        'absence'           => 'day/s',
        'tardy'             => 'min/s',
        'cutting'           => 'class/es',
        'cut_class'         => 'class/es',
        'cutting_suspected' => 'class/es',
        'subject_absence'   => 'class/es',
        'subject_tardy'     => 'min/s',
        'flag_ceremony_absence' => 'time/s',
        'flag_ceremony_tardy'   => 'min/s',
        'flag_retreat_absence'  => 'time/s',
        'flag_retreat_tardy'    => 'min/s',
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

    /** "Flag Ceremony" / "Flag Retreat" for a flag slip, null otherwise — printed in the Subject/s box. */
    public function getFlagEventLabelAttribute(): ?string
    {
        $event = self::FLAG_INFRACTIONS[$this->infraction_type][0] ?? null;

        return $event ? self::FLAG_EVENT_LABELS[$event] : null;
    }

    public function getAttachmentTypeLabelAttribute(): ?string
    {
        return $this->attachment_type ? (self::ATTACHMENT_TYPE_LABELS[$this->attachment_type] ?? null) : null;
    }

    /**
     * A voided slip is gone everywhere (lists, signing queues, printing, the adviser's view): its attendance rows
     * went back to Pending. Use withoutGlobalScope('notVoided') to reach one.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('notVoided', fn (Builder $q) => $q->whereNull($q->getModel()->getTable().'.voided_at'));
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(AdmissionSlipCorrection::class, 'slip_id');
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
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
