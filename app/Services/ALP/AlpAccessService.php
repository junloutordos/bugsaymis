<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;

class AlpAccessService
{
    public function canView(User $user, AlpProgramCycle $cycle): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyPermission(['alp.manage', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit'])
            || (int) $cycle->coordinator_id === (int) $user->id
            || (int) $cycle->adviser_id === (int) $user->id;
    }

    public function canManage(User $user, AlpProgramCycle $cycle): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyPermission(['alp.manage', 'alp.coordinate'])
            || (int) $cycle->coordinator_id === (int) $user->id
            || ($user->hasPermission('alp.advise') && (int) $cycle->adviser_id === (int) $user->id);
    }

    public function authorizeView(User $user, AlpProgramCycle $cycle): void
    {
        abort_unless($this->canView($user, $cycle), 403);
    }

    public function authorizeManage(User $user, AlpProgramCycle $cycle): void
    {
        abort_unless($this->canManage($user, $cycle), 403);
    }

    /**
     * Faculty Loading designation codes that mark the "Assistant CID Chief for Student Affairs" (DSA Chief) — mirrors
     * IPCRWorkflowService's ACIDAA_DESIGNATION_CODES pattern (prod code ACIDSA, dev fixtures may use SUP-ACIDSA).
     */
    private const DSA_CHIEF_DESIGNATION_CODES = ['ACIDSA', 'SUP-ACIDSA'];

    /** Current holder of the Supervisory ACIDSA (DSA Chief) designation, scoped to the current school year when one exists. */
    public function dsaChiefHolder(): ?User
    {
        $designationIds = Designation::whereIn('code', self::DSA_CHIEF_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Student Affairs%')
            ->pluck('id');

        $currentSyId = SchoolYear::where('is_current', true)->value('id');

        $userId = LoadAssignment::whereIn('designation_id', $designationIds)
            ->when($currentSyId, fn ($q) => $q->where('school_year_id', $currentSyId))
            ->latest('id')
            ->value('user_id');

        return $userId ? User::find($userId) : null;
    }

    /** Current holder of the OCD role, i.e. the Campus Director. */
    public function campusDirector(): ?User
    {
        return User::havingRole('OCD')->where('status', '<>', 'inactive')->first();
    }

    /** The DSA Chief signs "Recommended by" — exactly the person printed on the forms, never the CID Chief by role. */
    public function isDsaChief(User $user): bool
    {
        return (int) $this->dsaChiefHolder()?->id === (int) $user->id;
    }

    /** The ALP Coordinator: whoever holds the COORD-ALP designation for the current school year. */
    public function isAlpCoordinator(User $user): bool
    {
        $currentSyId = SchoolYear::where('is_current', true)->value('id');

        return $currentSyId && LoadAssignment::where('school_year_id', $currentSyId)
            ->where('user_id', $user->id)
            ->whereHas('designation', fn ($q) => $q->where('code', 'COORD-ALP'))
            ->exists();
    }

    public function isCampusDirector(User $user): bool
    {
        return $user->hasRole('OCD');
    }

    public function isCoordinatorFor(User $user, AlpProgramCycle $cycle): bool
    {
        return $user->hasAnyPermission(['alp.manage', 'alp.coordinate']) || (int) $cycle->coordinator_id === (int) $user->id;
    }

    /**
     * The workflow action this person can take on the cycle right now ('review' | 'recommend' | 'approve'), or null.
     * $adminBypass lets a superadmin act at every stage (the controller's rule); the inbox's print mode turns it off.
     */
    public function actingAction(User $user, AlpProgramCycle $cycle, bool $adminBypass = true): ?string
    {
        $admin = $adminBypass && $user->isSuperAdmin();

        return match ($cycle->status) {
            'pending_coordinator' => ($admin || $this->isCoordinatorFor($user, $cycle)) ? 'review' : null,
            'reviewed' => ($admin || $this->isDsaChief($user)) ? 'recommend' : null,
            'recommended' => ($admin || $this->isCampusDirector($user)) ? 'approve' : null,
            default => null,
        };
    }
}
