<?php

namespace App\Models\CID;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Competition extends Model
{
    protected $table = 'competitions';

    public const LEVELS = [
        'campus'        => 'Campus Level',
        'inter_campus'  => 'Inter Campus',
        'regional'      => 'Regional',
        'national'      => 'National',
        'international' => 'International',
    ];

    protected $fillable = [
        'title',
        'competition_type',
        'organizer',
        'venue',
        'level',
        'date_from',
        'date_to',
        'represents_pshs',
        'school_year_id',
        'remarks',
        'created_by',
        'it_job_request_id',
        'calendar_activity_id',
    ];

    protected $casts = [
        'date_from'       => 'date:Y-m-d',
        'date_to'         => 'date:Y-m-d',
        'represents_pshs' => 'boolean',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    public function participants(): HasMany
    {
        return $this->hasMany(CompetitionParticipant::class);
    }

    public function calendarActivity(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Planning\CalendarActivity::class, 'calendar_activity_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function itJobRequest(): BelongsTo
    {
        return $this->belongsTo(\App\Models\ITJobRequest::class, 'it_job_request_id');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function getLevelLabelAttribute(): string
    {
        return self::LEVELS[$this->level] ?? $this->level;
    }
}
