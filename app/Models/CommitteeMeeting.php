<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitteeMeeting extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_HELD      = 'held';
    public const STATUS_CANCELLED = 'cancelled';

    public const TYPES = ['regular', 'special', 'emergency'];

    protected $fillable = [
        'committee_id', 'title', 'type', 'scheduled_at', 'ends_at', 'venue', 'meeting_link', 'agenda', 'status',
        'quorum_required', 'minutes_text', 'minutes_path', 'minutes_filename', 'held_at', 'reminder_sent_at',
        'recorder_meeting_id', 'created_by',
    ];

    protected $casts = [
        'scheduled_at'     => 'datetime',
        'ends_at'          => 'datetime',
        'held_at'          => 'datetime',
        'reminder_sent_at' => 'datetime',
        'quorum_required'  => 'integer',
    ];

    public function committee()
    {
        return $this->belongsTo(Committee::class);
    }

    public function attendees()
    {
        return $this->hasMany(CommitteeMeetingAttendee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function actionItems()
    {
        return $this->hasMany(CommitteeTask::class, 'committee_meeting_id');
    }

    public function scopeUpcoming($q)
    {
        return $q->where('status', self::STATUS_SCHEDULED)->where('scheduled_at', '>=', now());
    }
}
