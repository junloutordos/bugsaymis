<?php
// ScmNarrative.php  (Task 13 adds the FIELDS whitelist constant)
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmNarrative extends Model
{
    protected $table = 'scm_narratives';

    protected $fillable = ['packet_id', 'student_id', 'kind', 'subject_key', 'fields', 'updated_by'];

    protected $casts = ['student_id' => 'integer', 'fields' => 'array'];
}
