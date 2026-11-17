<?php
// ScmSignatory.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmSignatory extends Model
{
    protected $table = 'scm_signatories';

    protected $fillable = ['role_key', 'base_role', 'display_name', 'title', 'mode', 'user_id', 'grade_min', 'grade_max', 'sort'];
}
