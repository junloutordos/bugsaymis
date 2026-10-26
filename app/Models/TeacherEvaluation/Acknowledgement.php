<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class Acknowledgement extends Model
{
    protected $table = 'teacher_eval_acknowledgements';
    protected $fillable = ['period_id', 'student_id', 'accepted_at'];
    protected $casts = ['accepted_at' => 'datetime'];
}
