<?php

namespace App\Policies;

use App\Models\Meetings\Meeting;
use App\Models\User;

class MeetingPolicy
{
    /** Recording and uploading are limited to roles holding `meetings.record` (Administrator bypasses). */
    public function record(User $user): bool
    {
        return $user->hasPermission('meetings.record');
    }

    public function view(User $user, Meeting $meeting): bool
    {
        return $user->isSuperAdmin()
            || $meeting->organizer_id === $user->id
            || $meeting->participants()->where('user_id', $user->id)->exists();
    }

    public function manage(User $user, Meeting $meeting): bool
    {
        return $user->isSuperAdmin() || $meeting->organizer_id === $user->id;
    }
}
