<?php

namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmFormIntervention extends Model
{
    public const MAX_ROWS = 6;     // the printed form has six lines in section B

    protected $table = 'scm_form_interventions';

    protected $fillable = ['packet_id', 'student_id', 'subject_key', 'sort', 'intervention_date', 'intervention', 'remarks', 'updated_by'];

    protected $casts = ['student_id' => 'integer', 'intervention_date' => 'date:Y-m-d'];
}
