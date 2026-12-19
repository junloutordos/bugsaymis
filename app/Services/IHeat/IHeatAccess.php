<?php

namespace App\Services\IHeat;

use App\Models\User;
use App\Services\HR\HazardCommitteeService;
use App\Services\HR\HazardReportService;

/**
 * Who may do what in iHEAT:
 *  - self-assess: an active Plantilla employee on the Hazard Pay roster;
 *  - review: a seat on the linked Hazard Allowance Committee, or iheat.review;
 *  - manage: iheat.manage (cycles, rubric, reports);
 *  - view: any of the above, or iheat.view.
 */
class IHeatAccess
{
    public function __construct(
        private HazardCommitteeService $committee,
        private HazardReportService $roster,
    ) {}

    public function canSelfAssess(User $user): bool
    {
        return $this->roster->rosterQuery()->whereKey($user->id)->exists();
    }

    public function canReview(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('iheat.review')
            || $this->committee->isMember($user);
    }

    public function canManage(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('iheat.manage');
    }

    public function canView(User $user): bool
    {
        return $user->hasPermission('iheat.view')
            || $this->canManage($user)
            || $this->canReview($user)
            || $this->canSelfAssess($user);
    }
}
