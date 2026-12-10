<?php

namespace App\Models\WorkSubstitution;

use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkSubstitutionPlanPeriod extends Model
{
    protected $fillable = [
        'plan_id', 'date', 'class_schedule_id', 'alp_program_cycle_id', 'section_id', 'subject_id', 'classroom_id',
        'section_label', 'room_label', 'start_time', 'end_time', 'substitute_user_id',
        'activities', 'expected_output',
        'accomplished', 'accomplished_at', 'accomplished_by_id', 'remarks',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'accomplished' => 'boolean',
        'accomplished_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(WorkSubstitutionPlan::class, 'plan_id');
    }

    public function substitute(): BelongsTo
    {
        return $this->belongsTo(User::class, 'substitute_user_id');
    }

    public function alpCycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function classSchedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class);
    }
}
