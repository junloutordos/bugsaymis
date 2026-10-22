<?php

namespace App\Models\HomeroomAttendance;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit + rate-limit row for "please log your class attendance" reminders an
 * adviser/coordinator sent to a subject teacher for one section.
 */
class AttendanceReminder extends Model
{
    protected $table = 'homeroom_attendance_reminders';

    protected $fillable = ['section_id', 'teacher_id', 'sent_by', 'source', 'channels', 'subjects', 'sent_at'];

    protected $casts = [
        'section_id' => 'integer',
        'subjects'   => 'array',
        'sent_at'    => 'datetime',
    ];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
