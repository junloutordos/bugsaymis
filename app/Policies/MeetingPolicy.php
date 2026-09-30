<?php

namespace App\Policies;

use App\Models\Meetings\Meeting;
use App\Models\User;

class MeetingPolicy
{
    /** "Any employee" — mirrors User::scopeEmployees() without a query (roles are eager-loaded for the session user). */
    public function record(User $user): bool
    {
        if ($user->account_type !== null) {
            return $user->account_type === 'employee';
        }

        return ! $user->roles->contains(fn ($r) => in_array($r->name, ['Student', 'Parent'], true));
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
