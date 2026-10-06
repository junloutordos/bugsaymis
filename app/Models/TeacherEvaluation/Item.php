<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $table = 'teacher_eval_items';
    public $timestamps = false;
    protected $fillable = ['section_id', 'number', 'text', 'sort_order'];
}
