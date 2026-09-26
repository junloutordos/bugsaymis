<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PraiseAwardType extends Model
{
    use SoftDeletes;

    public const SCORING_SCORED = 'scored';
    public const SCORING_ELIGIBILITY_ONLY = 'eligibility_only';
    public const SCORING_CLASSIFICATION = 'classification';

    protected $fillable = [
        'code', 'name', 'official_form_no', 'level', 'category', 'scoring_mode',
        'min_years_employed', 'min_vs_rating_periods', 'requires_clearance',
        'min_evaluators', 'rater_composition', 'classification_rule',
        'campus_cash_prize_max', 'campus_incentive_note',
        'is_active', 'created_by',
    ];

    protected $casts = [
        'requires_clearance' => 'boolean',
        'is_active' => 'boolean',
        'campus_cash_prize_max' => 'decimal:2',
        'rater_composition' => 'array',
        'classification_rule' => 'array',
    ];

    protected $attributes = [
        'level' => 'campus',
        'category' => 'individual',
        'scoring_mode' => self::SCORING_SCORED,
        'requires_clearance' => true,
        'min_evaluators' => 1,
        'is_active' => true,
    ];

    public function criteria()
    {
        return $this->hasMany(PraiseAwardCriterion::class, 'award_type_id')->orderBy('sort_order');
    }

    public function nominations()
    {
        return $this->hasMany(PraiseNomination::class, 'award_type_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isEligibilityOnly(): bool
    {
        return $this->scoring_mode === self::SCORING_ELIGIBILITY_ONLY;
    }

    public function isClassification(): bool
    {
        return $this->scoring_mode === self::SCORING_CLASSIFICATION;
    }

    public function hasRaterComposition(): bool
    {
        return ! empty($this->rater_composition);
    }
}
