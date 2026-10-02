<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmNarrative extends Model
{
    public const FIELDS = [
        'low_grade' => ['observable_academic', 'observable_behavioral', 'observable_attendance', 'reasons',
            'actions_student', 'actions_teacher', 'actions_adviser', 'actions_life_coach', 'actions_dorm_manager'],
        'anecdotal' => ['narrative', 'status'],
        'smct_gwa' => ['problem', 'actions_adviser', 'actions_teacher'],
    ];

    protected $table = 'scm_narratives';

    protected $fillable = ['packet_id', 'student_id', 'kind', 'subject_key', 'fields', 'updated_by'];

    protected $casts = ['student_id' => 'integer', 'fields' => 'array'];
}
