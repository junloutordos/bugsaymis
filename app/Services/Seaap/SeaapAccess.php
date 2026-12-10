<?php

namespace App\Services\Seaap;

use App\Models\User;
use App\Services\ALP\AlpAccessService;

class SeaapAccess
{
    public function __construct(private AlpAccessService $alp) {}

    /** Create, open, close, moderate and release: the ALP Coordinator and administrators. */
    public function canManage(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyPermission(['alp.manage', 'alp.coordinate'])
            || $this->alp->isAlpCoordinator($user);
    }

    /** Every club's result: those who manage, the ACIDSA and the Campus Director. */
    public function canViewAll(User $user): bool
    {
        return $this->canManage($user) || $this->alp->isDsaChief($user) || $this->alp->isCampusDirector($user);
    }
}
