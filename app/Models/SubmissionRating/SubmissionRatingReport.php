<?php

namespace App\Models\SubmissionRating;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Submission Rating Report sheet: an academic unit's ratings of one document type for one quarter.
 * Unit head signs → ACIDAA → CID Chief acknowledges. Every write goes through SubmissionRatingReportService.
 */
class SubmissionRatingReport extends Model
{
    public const STATUS_DRAFT = 'draft';                   // collecting / rating, or returned
    public const STATUS_AWAITING_ACIDAA = 'awaiting_acidaa'; // unit head signed
    public const STATUS_AWAITING_CID = 'awaiting_cid';     // ACIDAA signed
    public const STATUS_ACKNOWLEDGED = 'acknowledged';     // CID Chief signed — final

    public const OPEN_STATUSES = [self::STATUS_AWAITING_ACIDAA, self::STATUS_AWAITING_CID];

    public const STAGE_PREPARED = 'sr_report_prepared';
    public const STAGE_ACIDAA = 'sr_report_acidaa';
    public const STAGE_CID = 'sr_report_cid';

    protected $table = 'submission_rating_reports';

    protected $guarded = [];

    protected $casts = [
        'school_year_id' => 'integer',
        'academic_unit_id' => 'integer',
        'document_type_id' => 'integer',
        'quarter' => 'integer',
        'cycle' => 'integer',
        'snapshot' => 'array',
        'prepared_at' => 'datetime',
        'acidaa_at' => 'datetime',
        'cid_at' => 'datetime',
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

    /** The head may still change entries and ratings. */
    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(SubmissionRatingDocumentType::class, 'document_type_id');
    }

    public function academicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class, 'academic_unit_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SubmissionRatingEntry::class, 'report_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_id');
    }

    public function acidaaBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acidaa_by_id');
    }

    public function cidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cid_by_id');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by_id');
    }
}
