<?php

namespace App\Models\ClassRecord;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Summary of ILA Compliance for one section and quarter: ACIDAA prepares → CID Chief notes → Campus Director notes.
 * No row means nobody has submitted yet.
 */
class IlaComplianceSummary extends Model
{
    public const STATUS_DRAFT = 'draft';                   // never submitted, or returned
    public const STATUS_AWAITING_CID = 'awaiting_cid';     // ACIDAA signed
    public const STATUS_AWAITING_DIRECTOR = 'awaiting_director'; // CID Chief signed
    public const STATUS_APPROVED = 'approved';             // Campus Director signed — final

    public const OPEN_STATUSES = [self::STATUS_AWAITING_CID, self::STATUS_AWAITING_DIRECTOR];

    public const STAGE_PREPARED = 'ila_summary_prepared';
    public const STAGE_CID = 'ila_summary_cid_noted';
    public const STAGE_DIRECTOR = 'ila_summary_director_noted';

    protected $table = 'ila_compliance_summaries';

    // Unguarded: every write goes through IlaComplianceSummaryService.
    protected $guarded = [];

    protected $casts = [
        'school_year_id' => 'integer',
        'section_id' => 'integer',
        'quarter' => 'integer',
        'cycle' => 'integer',
        'snapshot' => 'array',
        'prepared_at' => 'datetime',
        'cid_at' => 'datetime',
        'director_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_id');
    }

    public function cidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cid_by_id');
    }

    public function directorBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'director_by_id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by_id');
    }
}
