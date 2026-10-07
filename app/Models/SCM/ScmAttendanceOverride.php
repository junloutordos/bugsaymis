<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmAttendanceOverride extends Model
{
    protected $table = 'scm_attendance_overrides';

    protected $fillable = ['section_id', 'school_year_id', 'student_id', 'month', 'category', 'value', 'reason', 'updated_by'];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'student_id' => 'integer', 'value' => 'integer'];
}
