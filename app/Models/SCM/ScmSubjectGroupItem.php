<?php
// ScmSubjectGroupItem.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmSubjectGroupItem extends Model
{
    protected $table = 'scm_subject_group_items';

    protected $fillable = ['group_id', 'label', 'slot_key', 'patterns', 'subject_ids', 'weight', 'in_smct', 'sort'];

    protected $casts = ['weight' => 'float', 'in_smct' => 'boolean', 'sort' => 'integer', 'subject_ids' => 'array'];

    /** @return list<string> the pipe-separated, case-insensitive subject-name fragments this slot matches */
    public function patternList(): array
    {
        return array_values(array_filter(array_map('trim', explode('|', (string) $this->patterns))));
    }
}
