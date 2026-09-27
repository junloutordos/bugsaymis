<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSurveyRoster extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'respondent_type', 'student_id', 'user_id', 'rater_source', 'added_by'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function hasResponded(): bool
    {
        $query = PraiseCriterionScore::where('nomination_id', $this->nomination_id)->where('criterion_id', $this->criterion_id);

        return $this->respondent_type === 'student'
            ? $query->where('rater_student_id', $this->student_id)->exists()
            : $query->where('rater_id', $this->user_id)->exists();
    }

    /**
     * Which PraiseSurveyQuestion::audience value applies to this roster row's respondent:
     * 'student' for a student roster row, the roster's own rater_source for a staff row
     * (e.g. 'teacher_auh' for Ethics), or null for a staff row with no rater_source
     * (KaGADlingan's single untagged question set).
     */
    public function questionsAudience(): ?string
    {
        return $this->respondent_type === 'student' ? 'student' : $this->rater_source;
    }
}
