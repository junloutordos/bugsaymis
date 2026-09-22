<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseAwardCriterion extends Model
{
    protected $fillable = ['award_type_id', 'label', 'description', 'weight', 'sort_order', 'sub_criteria'];

    protected $casts = [
        'weight' => 'decimal:2',
        'sub_criteria' => 'array',
    ];

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public function scores()
    {
        return $this->hasMany(PraiseCriterionScore::class, 'criterion_id');
    }
}
