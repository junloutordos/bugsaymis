<?php

namespace App\Models\IHeat;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One employee's iHEAT self-assessment for a cycle. */
class Assessment extends Model
{
    public const DRAFT        = 'draft';
    public const SUBMITTED    = 'submitted';
    public const UNDER_REVIEW = 'under_review';
    public const RETURNED     = 'returned';
    public const APPROVED     = 'approved';
    public const DECLINED     = 'declined';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::UNDER_REVIEW, self::RETURNED, self::APPROVED, self::DECLINED];

    protected $table = 'iheat_assessments';

    protected $fillable = [
        'cycle_id', 'user_id', 'status', 'revision', 'workstation', 'answers', 'declared_scores', 'final_scores', 'adjustments',
        'declared_index', 'final_index', 'category', 'rubric_snapshot', 'signatories', 'consent_at', 'feedback',
        'evidence_key', 'submitted_at', 'decided_at',
    ];

    protected $casts = [
        'answers'         => 'array',
        'declared_scores' => 'array',
        'final_scores'    => 'array',
        'adjustments'     => 'array',
        'rubric_snapshot' => 'array',
        'signatories'     => 'array',
        'declared_index'  => 'decimal:2',
        'final_index'     => 'decimal:2',
        'consent_at'      => 'datetime',
        'submitted_at'    => 'datetime',
        'decided_at'      => 'datetime',
    ];

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(Cycle::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class)->orderBy('created_at')->orderBy('id');
    }

    public function signatures(): MorphMany
    {
        return $this->morphMany(\App\Models\DigitalSignature::class, 'signable');
    }

    public function signoffs(): HasMany
    {
        return $this->hasMany(Signoff::class);
    }

    public function isEditableByOwner(): bool
    {
        return in_array($this->status, [self::DRAFT, self::RETURNED], true);
    }

    public function reference(): string
    {
        return 'iHEAT-'.$this->cycle_id.'-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }
}
