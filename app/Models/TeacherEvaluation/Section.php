<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    protected $table = 'teacher_eval_sections';
    public $timestamps = false;
    protected $fillable = ['form_id', 'number', 'title', 'weight', 'sort_order'];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'section_id')->orderBy('sort_order');
    }
}
