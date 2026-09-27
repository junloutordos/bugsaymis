<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCriterionScore extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'rater_id', 'rater_student_id', 'score', 'item_scores', 'remarks', 'rater_source'];

    protected $casts = ['score' => 'decimal:2', 'item_scores' => 'array'];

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

    public function raterStudent()
    {
        return $this->belongsTo(Student::class, 'rater_student_id');
    }
}
