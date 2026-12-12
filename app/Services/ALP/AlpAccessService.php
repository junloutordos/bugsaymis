<?php

namespace App\Services\ALP;

use App\Models\DigitalSignature;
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
    private function dsaChiefDesignationIds(): \Illuminate\Support\Collection
    {
        return Designation::whereIn('code', self::DSA_CHIEF_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Student Affairs%')
            ->pluck('id');
    }

    /**
     * An accredited ALP of the current school year whose recommendation was never signed by anyone who has held
     * ACIDSA (e.g. an Administrator clicked it). The ACIDSA may sign it late; the accreditation stands.
     */
    public function needsLateRecommendation(AlpProgramCycle $cycle): bool
    {
        if (! in_array($cycle->status, ['accredited', 'closed'], true)
            || (int) $cycle->school_year_id !== (int) SchoolYear::where('is_current', true)->value('id')) {
            return false;
        }

        return ! DigitalSignature::where('signable_type', AlpProgramCycle::class)
            ->where('signable_id', $cycle->id)
            ->where('metadata->stage', 'acid_student_affairs')
            ->whereIn('signer_id', LoadAssignment::whereIn('designation_id', $this->dsaChiefDesignationIds())->select('user_id'))
            ->exists();
    }

    public function dsaChiefHolder(): ?User
    {
        $designationIds = $this->dsaChiefDesignationIds();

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

    /** Active holders of a role, those who head a division first (shared office accounts hold the same roles). */
    private function roleHolders(string $role): \Illuminate\Support\Collection
    {
        $chiefIds = \App\Models\Division::whereNotNull('division_chief_id')->pluck('division_chief_id');

        return User::havingRole($role)->where('status', '<>', 'inactive')->orderBy('id')->get()
            ->sortBy(fn (User $u) => $chiefIds->contains($u->id) ? 0 : 1)->values();
    }

    /** The CID Chief of the Recommending Approval block. The DSA Chief also holds the CID Chief role, so is never picked for it. */
    public function cidChiefHolder(): ?User
    {
        $dsa = $this->dsaChiefHolder()?->id;

        return $this->roleHolders('CID Chief')->first(fn (User $u) => (int) $u->id !== (int) $dsa);
    }

    public function divisionChiefHolder(string $role): ?User
    {
        return $this->roleHolders($role)->first();
    }

    /** Someone who holds a role, or failing that whose position names it (the Accountant and Budget Officer carry only Staff). */
    public function positionHolder(string $role, string $positionNeedle): ?User
    {
        return $this->roleHolders($role)->first()
            ?? User::where('status', '<>', 'inactive')->where('position', 'like', "%{$positionNeedle}%")->orderBy('id')->first();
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

    /** A package may be sent back only by whoever it is waiting for (an Administrator may at any waiting stage). */
    public function canReturn(User $user, AlpProgramCycle $cycle): bool
    {
        return in_array($cycle->status, ['pending_coordinator', 'reviewed', 'recommended'], true)
            && ($user->isSuperAdmin() || $this->actingAction($user, $cycle) !== null);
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
            // Recommending and accrediting are the officers' own signatures: no administrator override.
            'reviewed' => $this->isDsaChief($user) ? 'recommend' : null,
            'recommended' => $this->isCampusDirector($user) ? 'approve' : null,
            'accredited', 'closed' => $this->isDsaChief($user) && $this->needsLateRecommendation($cycle) ? 'late_recommend' : null,
            default => null,
        };
    }
}
