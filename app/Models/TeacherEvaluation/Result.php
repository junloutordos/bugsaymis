<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\Subject;
use App\Models\DigitalSignature;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Result extends Model
{
    protected $table = 'teacher_eval_results';
    protected $fillable = [
        'period_id', 'teacher_id', 'subject_id', 'grade_level', 'respondent_count', 'enrolled_count',
        'item_scores', 'section_scores', 'section_breakdown', 'gwa', 'comments_visible_to_teacher',
        'remarks_positive', 'remarks_suggestions', 'remarks_status', 'released_at', 'released_by', 'release_version', 'released_snapshot', 'release_signature_id',
    ];
    protected $casts = [
        'item_scores' => 'array', 'section_scores' => 'array', 'section_breakdown' => 'array',
        'gwa' => 'float', 'comments_visible_to_teacher' => 'boolean', 'released_at' => 'datetime',
        'released_snapshot' => 'array',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function subject(): BelongsTo { return $this->belongsTo(Subject::class, 'subject_id'); }

    public function releaseSignature(): BelongsTo { return $this->belongsTo(DigitalSignature::class, 'release_signature_id'); }

    public function isReleased(): bool { return $this->released_at !== null; }
}
