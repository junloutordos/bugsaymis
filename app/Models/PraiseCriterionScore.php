<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCriterionScore extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'rater_id', 'score', 'remarks', 'rater_source'];

    protected $casts = ['score' => 'decimal:2'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }

    public function rater()
    {
        return $this->belongsTo(User::class, 'rater_id');
    }
}
