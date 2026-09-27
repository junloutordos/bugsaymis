<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSurveyQuestion extends Model
{
    protected $fillable = ['criterion_id', 'label', 'audience', 'sort_order'];

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }
}
