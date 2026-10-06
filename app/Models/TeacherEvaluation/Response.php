<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Response extends Model
{
    protected $table = 'teacher_eval_responses';
    public $timestamps = false;
    protected $fillable = [
        'period_id', 'teacher_id', 'subject_id', 'section_id', 'grade_level', 'strengths', 'suggestions',
        'strengths_hidden', 'suggestions_hidden', 'moderated_by',
    ];
    protected $casts = ['strengths_hidden' => 'boolean', 'suggestions_hidden' => 'boolean'];

    public function items(): HasMany { return $this->hasMany(ResponseItem::class, 'response_id'); }
}
