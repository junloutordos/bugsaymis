<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PraiseNomination extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_SCREENED_PASS = 'screened_pass';
    public const STATUS_SCREENED_FAIL = 'screened_fail';
    public const STATUS_UNDER_EVALUATION = 'under_evaluation';
    public const STATUS_EVALUATED = 'evaluated';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_AWARDED = 'awarded';

    protected $fillable = [
        'award_type_id', 'level', 'nominee_id', 'nominated_by', 'team_members',
        'narrative_fields', 'supporting_documents', 'qualification_snapshot', 'extra_fields',
        'status', 'period', 'remarks', 'pdf_path',
    ];

    protected $casts = [
        'team_members' => 'array',
        'narrative_fields' => 'array',
        'supporting_documents' => 'array',
        'qualification_snapshot' => 'array',
        'extra_fields' => 'array',
    ];

    protected $attributes = [
        'level' => 'campus',
        'status' => self::STATUS_SUBMITTED,
    ];

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public function nominee()
    {
        return $this->belongsTo(User::class, 'nominee_id');
    }

    public function nominator()
    {
        return $this->belongsTo(User::class, 'nominated_by');
    }

    public function criterionScores()
    {
        return $this->hasMany(PraiseCriterionScore::class, 'nomination_id');
    }

    public function reward()
    {
        return $this->hasOne(Reward::class, 'nomination_id');
    }

    public function logs()
    {
        return $this->hasMany(RecognitionLog::class, 'nomination_id')->orderBy('acted_at');
    }
}
