<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class ReminderRun extends Model
{
    protected $table = 'teacher_eval_reminder_runs';
    public $timestamps = false;
    protected $fillable = ['ran_at', 'sent_count'];
    protected $casts = ['ran_at' => 'datetime'];
}
