<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImprovementPlan extends Model
{
    protected $table = 'teacher_eval_improvement_plans';
    protected $fillable = [
        'period_id', 'teacher_id', 'auh_id', 'status', 'return_note', 'teacher_agreed_at', 'auh_confirmed_at',
        'auh_confirmed_by', 'chief_approved_at', 'chief_approved_by', 'completed_at', 'last_reminded_on',
    ];
    protected $casts = [
        'teacher_agreed_at' => 'datetime', 'auh_confirmed_at' => 'datetime', 'chief_approved_at' => 'datetime',
        'completed_at' => 'datetime', 'last_reminded_on' => 'date',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function auh(): BelongsTo { return $this->belongsTo(User::class, 'auh_id'); }
    public function actions(): HasMany { return $this->hasMany(PlanAction::class, 'plan_id')->orderBy('due_date')->orderBy('id'); }
}
