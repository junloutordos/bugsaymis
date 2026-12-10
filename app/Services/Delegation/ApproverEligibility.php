<?php

namespace App\Services\Delegation;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\HR\UnitHead;
use App\Models\Office;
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
            || $user->hasAnyPermission((array) config('delegation.approver_permissions', []))
            || Division::where('division_chief_id', $user->id)->exists()
            || UnitHead::where('user_id', $user->id)->where('is_current', true)->exists()
            || Office::where('unit_head', $user->id)->exists()   // the Academic Unit Head of the class-record chain
            || AcademicUnit::active()->where('head_user_id', $user->id)
                ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))->exists()
            || $this->holdsAcidaa($user);
    }

    /** Every active employee who currently holds approval authority (for a secretary's delegator picker). @return array<int,int> */
    public function approverIds(): array
    {
        $ids = User::employees()->where('status', '<>', 'inactive')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', (array) config('delegation.approver_roles', [])))->pluck('id')
            ->merge(User::employees()->where('status', '<>', 'inactive')->whereHas('roles.permissions', fn ($q) => $q->whereIn('name', (array) config('delegation.approver_permissions', [])))->pluck('id'))
            ->merge(Division::whereNotNull('division_chief_id')->pluck('division_chief_id'))
            ->merge(UnitHead::where('is_current', true)->pluck('user_id'))
            ->merge(Office::whereNotNull('unit_head')->pluck('unit_head'))
            ->merge(AcademicUnit::active()->whereNotNull('head_user_id')->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))->pluck('head_user_id'))
            ->merge($this->acidaaIds())
            ->unique()->values();

        return User::employees()->where('status', '<>', 'inactive')->whereIn('id', $ids)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Administrator'))->pluck('id')->all();
    }

    private function holdsAcidaa(User $user): bool
    {
        return $this->acidaaAssignments()->where('user_id', $user->id)->exists();
    }

    private function acidaaIds()
    {
        return $this->acidaaAssignments()->pluck('user_id');
    }

    private function acidaaAssignments()
    {
        $ids = Designation::whereIn('code', ['ACIDAA', 'SUP-ACIDAA'])
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $ids)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true));
    }
}
