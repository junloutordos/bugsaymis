<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Form extends Model
{
    protected $table = 'teacher_eval_forms';
    protected $fillable = ['code', 'version', 'revision_date', 'status', 'locked_at'];
    protected $casts = ['revision_date' => 'date:Y-m-d', 'locked_at' => 'datetime'];

    public function sections(): HasMany
    {
        return $this->hasMany(Section::class, 'form_id')->orderBy('sort_order');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
