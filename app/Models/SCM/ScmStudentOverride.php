<?php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmStudentOverride extends Model
{
    protected $table = 'scm_student_overrides';

    protected $fillable = ['school_year_id', 'student_id', 'field', 'value', 'reason', 'updated_by'];

    protected $casts = ['school_year_id' => 'integer', 'student_id' => 'integer'];
}
