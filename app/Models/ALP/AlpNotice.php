<?php

namespace App\Models\ALP;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AlpNotice extends Model
{
    public const CATEGORIES = ['announcement', 'memo', 'class_suspension', 'schedule_change', 'advisory'];

    /** Categories that say "no ALP session on these dates" and so need effectivity dates. */
    public const SUSPENDING = ['class_suspension', 'schedule_change'];

    protected $table = 'alp_notices';

    protected $fillable = [
        'school_year_id', 'category', 'title', 'body', 'memo_no', 'issued_by', 'date_issued', 'effective_from', 'effective_to',
        'audience', 'status', 'published_at', 'record_only', 'notified_at', 'created_by', 'archived_at', 'archived_by', 'archive_reason', 'deleted_at', 'deleted_by', 'delete_reason',
    ];

    protected $casts = [
        'date_issued' => 'date:Y-m-d', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d',
        'published_at' => 'datetime', 'archived_at' => 'datetime', 'notified_at' => 'datetime', 'deleted_at' => 'datetime', 'record_only' => 'boolean',
    ];

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cycles(): BelongsToMany
    {
        return $this->belongsToMany(AlpProgramCycle::class, 'alp_notice_cycles', 'alp_notice_id', 'alp_program_cycle_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(AlpNoticeFile::class)->whereNull('removed_at');
    }

    public function isSuspending(): bool
    {
        return in_array($this->category, self::SUSPENDING, true);
    }
}
