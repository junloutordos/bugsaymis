<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class ResponseItem extends Model
{
    protected $table = 'teacher_eval_response_items';
    public $timestamps = false;
    protected $fillable = ['response_id', 'item_id', 'score'];
}
