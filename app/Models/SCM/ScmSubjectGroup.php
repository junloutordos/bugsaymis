<?php
// ScmSubjectGroup.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScmSubjectGroup extends Model
{
    protected $table = 'scm_subject_groups';

    protected $fillable = ['school_year_id', 'level_id', 'strand', 'label'];

    protected $casts = ['school_year_id' => 'integer', 'level_id' => 'integer'];

    public function items(): HasMany
    {
        return $this->hasMany(ScmSubjectGroupItem::class, 'group_id')->orderBy('sort');
    }
}
