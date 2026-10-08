<?php
// ScmSignatory.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmSignatory extends Model
{
    protected $table = 'scm_signatories';

    protected $fillable = ['role_key', 'display_name', 'title', 'mode', 'user_id', 'sort'];
}
