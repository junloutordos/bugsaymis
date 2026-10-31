<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitteeMeetingAttendee extends Model
{
    public const STATUSES = ['invited', 'present', 'absent', 'excused'];

    protected $fillable = ['committee_meeting_id', 'user_id', 'status'];

    public function meeting()
    {
        return $this->belongsTo(CommitteeMeeting::class, 'committee_meeting_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
