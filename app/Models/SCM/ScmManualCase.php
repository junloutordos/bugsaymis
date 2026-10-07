<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmManualCase extends Model
{
    public const STATUSES = ['filed', 'received', 'under_review', 'resolved'];

    protected $table = 'scm_manual_cases';

    protected $fillable = [
        'section_id', 'school_year_id', 'student_id', 'incident_date', 'offense', 'status',
        'action_taken', 'reason', 'created_by', 'updated_by',
    ];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'student_id' => 'integer', 'incident_date' => 'date'];
}
