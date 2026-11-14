<?php

namespace App\Models\Calendar;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CalendarEvent extends Model
{
    protected $table = 'calendar_events';

    protected $fillable = [
        'user_id', 'title', 'description', 'location', 'starts_at', 'ends_at', 'all_day', 'color',
        'google_event_id', 'google_etag', 'google_updated_at', 'sync_status', 'source',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'google_updated_at' => 'datetime',
        'all_day' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Instances of a recurring Google event (ids look like `<base>_<timestamp>`) are read-only in Phase 1. */
    public function isRecurringInstance(): bool
    {
        return $this->source === 'google' && str_contains((string) $this->google_event_id, '_');
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(CalendarEventReminder::class);
    }
}
