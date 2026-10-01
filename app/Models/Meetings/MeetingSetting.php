<?php

namespace App\Models\Meetings;

use Illuminate\Database\Eloquent\Model;

class MeetingSetting extends Model
{
    public $incrementing = false;

    protected $fillable = [
        'campus_monthly_minutes', 'user_monthly_minutes', 'per_meeting_max_minutes',
        'auto_transcribe_max_minutes', 'pending_purge_days', 'idle_minutes',
    ];

    protected $casts = [
        'campus_monthly_minutes' => 'integer', 'user_monthly_minutes' => 'integer', 'per_meeting_max_minutes' => 'integer',
        'auto_transcribe_max_minutes' => 'integer', 'pending_purge_days' => 'integer', 'idle_minutes' => 'integer',
    ];

    /** The single settings row (id 1); created with the column defaults the first time it is needed. */
    public static function current(): self
    {
        $row = static::find(1) ?? static::forceCreate(['id' => 1]);

        return $row->refresh();
    }
}
