<?php

namespace App\Services\Delegation;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\HR\UnitHead;
use App\Models\User;

/** Whether someone holds approval authority worth delegating. */
class ApproverEligibility
{
    public function isApprover(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return false; // Administrators already have full access
        }

        return $user->hasAnyRole((array) config('delegation.approver_roles', []))
            || Division::where('division_chief_id', $user->id)->exists()
            || UnitHead::where('user_id', $user->id)->where('is_current', true)->exists()
            || AcademicUnit::active()->where('head_user_id', $user->id)
                ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))->exists()
            || $this->holdsAcidaa($user);
    }

    private function holdsAcidaa(User $user): bool
    {
        $ids = Designation::whereIn('code', ['ACIDAA', 'SUP-ACIDAA'])
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $ids)
            ->where('user_id', $user->id)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->exists();
    }
}
