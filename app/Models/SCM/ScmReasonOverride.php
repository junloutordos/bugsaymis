<?php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmReasonOverride extends Model
{
    protected $table = 'scm_reason_overrides';

    protected $fillable = ['section_id', 'school_year_id', 'quarter', 'kind', 'reason', 'count', 'justification', 'updated_by'];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'quarter' => 'integer', 'count' => 'integer'];
}
