<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanAction extends Model
{
    protected $table = 'teacher_eval_plan_actions';
    protected $fillable = [
        'plan_id', 'section_id', 'focus', 'action', 'timeline', 'due_date', 'status', 'progress_note',
        'completed_at', 'updated_by', 'last_reminded_on',
    ];
    protected $casts = ['due_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'last_reminded_on' => 'date'];

    public function plan(): BelongsTo { return $this->belongsTo(ImprovementPlan::class, 'plan_id'); }
}
