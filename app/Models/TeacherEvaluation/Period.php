<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Period extends Model
{
    protected $table = 'teacher_eval_periods';
    protected $fillable = [
        'school_year_id', 'academic_term_id', 'form_id', 'name', 'opens_on', 'closes_on', 'status', 'campus_only',
        'opened_at', 'opened_by', 'closed_at', 'closed_by', 'finalized_at', 'finalized_by',
    ];
    protected $casts = [
        'opens_on' => 'date:Y-m-d', 'closes_on' => 'date:Y-m-d',
        'campus_only' => 'boolean', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'finalized_at' => 'datetime',
    ];

    public function form(): BelongsTo { return $this->belongsTo(Form::class, 'form_id'); }
    public function schoolYear(): BelongsTo { return $this->belongsTo(SchoolYear::class); }
    public function term(): BelongsTo { return $this->belongsTo(AcademicTerm::class, 'academic_term_id'); }
    public function tasks(): HasMany { return $this->hasMany(Task::class, 'period_id'); }
    public function results(): HasMany { return $this->hasMany(Result::class, 'period_id'); }

    public function isOpen(): bool { return $this->status === 'open'; }
}
