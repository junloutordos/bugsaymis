<?php

namespace App\Models\HomeroomAttendance;

use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionSlipRequest extends Model
{
    protected $table = 'admission_slip_requests';

    protected $fillable = [
        'student_id', 'section_id', 'school_year_id', 'items', 'reason', 'attachment_type',
        'supporting_document_path', 'status', 'reviewed_by', 'reviewed_at', 'decision_note', 'admission_slip_ids',
    ];

    protected $casts = [
        'student_id'         => 'integer',
        'section_id'         => 'integer',
        'school_year_id'     => 'integer',
        'reviewed_by'        => 'integer',
        'items'              => 'array',
        'admission_slip_ids' => 'array',
        'reviewed_at'        => 'datetime',
    ];

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
