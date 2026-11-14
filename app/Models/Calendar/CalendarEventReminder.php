<?php

namespace App\Models\Calendar;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarEventReminder extends Model
{
    protected $table = 'calendar_event_reminders';

    protected $fillable = ['calendar_event_id', 'minutes_before', 'channels', 'remind_at', 'sent_at'];

    protected $casts = [
        'channels' => 'array',
        'remind_at' => 'datetime',
        'sent_at' => 'datetime',
        'minutes_before' => 'integer',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CalendarEvent::class, 'calendar_event_id');
    }
}
