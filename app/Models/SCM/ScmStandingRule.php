<?php
// ScmStandingRule.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmStandingRule extends Model
{
    protected $table = 'scm_standing_rules';

    protected $fillable = ['school_year_id', 'key', 'value'];

    protected $casts = ['value' => 'float'];
}
