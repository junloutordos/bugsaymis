<?php

namespace App\Services\HR;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Who may use the Hazard Pay module. Committee members of the linked
 * Hazard Allowance Committee get full working access through their seat (no
 * permission to keep in step with the roster); HR keeps it through
 * hazard.view / hazard.manage.
 */
class HazardAccess
{
    public function __construct(private HazardCommitteeService $committee) {}

    public function isMember(User $user): bool
    {
        return $this->committee->isMember($user);
    }

    public function canView(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyPermission(['hazard.view', 'hazard.manage'])
            || $this->isMember($user);
    }

    public function canManage(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('hazard.manage') || $this->isMember($user);
    }

    /** Changing which committee is the Hazard Committee is not something a seat grants. */
    public function canLinkCommittee(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['hazard.manage', 'committees.manage']);
    }

    public function canReopen(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('hazard.manage') || $this->committee->isChair($user);
    }

    /** Cached flag for the sidebar (same pattern as the other nav flags). */
    public function sidebarFlag(User $user): bool
    {
        return Cache::remember('badge.hazard_member.u'.$user->id, 300, fn () => $this->isMember($user));
    }
}
