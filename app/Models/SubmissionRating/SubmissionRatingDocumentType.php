<?php

namespace App\Models\SubmissionRating;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A kind of document unit members submit (TOS/AK/TQ, SIM, ...) with its editable Q/E/T rubric text. */
class SubmissionRatingDocumentType extends Model
{
    protected $table = 'submission_rating_document_types';

    protected $fillable = [
        'code', 'name', 'requires_subject',
        'rubric_quality', 'rubric_efficiency', 'rubric_timeliness',
        'sort_order', 'is_active',
    ];

    protected $casts = [
        'requires_subject' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(SubmissionRatingReport::class, 'document_type_id');
    }
}
