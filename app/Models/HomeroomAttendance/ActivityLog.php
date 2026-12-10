<?php

namespace App\Models\HomeroomAttendance;

use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ActivityLog extends Model
{
    protected $table = 'homeroom_activity_logs';

    protected $fillable = [
        'section_id',
        'title',
        'activity_date',
        'is_off_campus',
        'is_leap',
        'ams_activity_id',
        'ams_synced',
        'session',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'section_id'    => 'integer',
        'activity_date' => 'date:Y-m-d',
        'is_off_campus' => 'boolean',
        'is_leap'       => 'boolean',
        'ams_synced'    => 'boolean',
    ];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Does the AM / PM session count for this activity? */
    public function heldSession(string $half): bool
    {
        return $this->session === 'whole' || $this->session === $half;
    }

    public function records(): HasMany
    {
        return $this->hasMany(ActivityRecord::class, 'homeroom_activity_log_id');
    }
}
