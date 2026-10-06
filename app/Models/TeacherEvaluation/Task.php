<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\Section as ClassSection;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Task extends Model
{
    protected $table = 'teacher_eval_tasks';
    public $timestamps = false;
    protected $fillable = [
        'period_id', 'student_id', 'load_assignment_id', 'teacher_id', 'subject_id', 'section_id',
        'grade_level', 'status', 'draft', 'submitted_on', 'excuse_reason',
    ];
    protected $casts = ['draft' => 'array', 'submitted_on' => 'date:Y-m-d'];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function subject(): BelongsTo { return $this->belongsTo(Subject::class, 'subject_id'); }
    public function section(): BelongsTo { return $this->belongsTo(ClassSection::class, 'section_id'); }

    public function isDone(): bool { return in_array($this->status, ['submitted', 'excused'], true); }
}
