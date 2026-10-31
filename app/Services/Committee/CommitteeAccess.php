<?php

namespace App\Services\Committee;

use App\Models\Committee;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\User;

/**
 * Single source of truth for "who may do what on THIS committee".
 *
 * Authority is by identity on the committee (head / co-chair / secretary / member, read from the catalog:
 * committees.head_id + the committee_user pivot, with the term assignment as a fallback), never by role name.
 * A sub-committee's officers are also recognised on the parent, and the parent's chair covers its sub-committees.
 * Global overrides come from permissions: committees.manage (catalog admin) and faculty_loading.manage.
 */
class CommitteeAccess
{
    /** Per-request memo: "userId:committeeId" => ['head'=>bool, 'co_chair'=>bool, 'secretary'=>bool, 'member'=>bool] */
    private array $memo = [];

    public function isAdmin(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('committees.manage')
            || $user->hasPermission('faculty_loading.manage');
    }

    /** @return array{head:bool,co_chair:bool,secretary:bool,member:bool} */
    public function standing(User $user, Committee $committee): array
    {
        $key = $user->id . ':' . $committee->id;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $ids = array_values(array_filter([$committee->id, $committee->parent_committee_id]));
        $s   = ['head' => false, 'co_chair' => false, 'secretary' => false, 'member' => false];

        if (Committee::whereIn('id', $ids)->where('head_id', $user->id)->exists()) {
            $s['head'] = $s['member'] = true;
        }

        $pivotRoles = \DB::table('committee_user')->whereIn('committee_id', $ids)->where('user_id', $user->id)->pluck('role');
        foreach ($pivotRoles as $role) {
            $s['member'] = true;
            if ($role === 'co_chair')  $s['co_chair']  = true;
            if ($role === 'secretary') $s['secretary'] = true;
        }

        $assignmentRoles = FacultyCommitteeAssignment::whereIn('committee_id', $ids)
            ->where('user_id', $user->id)->where('status', 'active')->pluck('role');
        foreach ($assignmentRoles as $role) {
            $s['member'] = true;
            if ($role === 'chairperson') $s['head'] = true;
            if ($role === 'co_chair')    $s['co_chair'] = true;
            if ($role === 'secretary')   $s['secretary'] = true;
        }

        return $this->memo[$key] = $s;
    }

    /** Chair or co-chair (of this committee, or of its parent when this is a sub-committee). */
    public function isChair(User $user, Committee $committee): bool
    {
        $s = $this->standing($user, $committee);

        return $s['head'] || $s['co_chair'];
    }

    public function isMember(User $user, Committee $committee): bool
    {
        return $this->standing($user, $committee)['member'];
    }

    public function canView(User $user, Committee $committee): bool
    {
        return $this->isAdmin($user) || $user->hasPermission('committees.view') || $this->isMember($user, $committee);
    }

    /** Roster add/remove. Revoked committees are frozen for everyone except catalog admins. */
    public function canManageRoster(User $user, Committee $committee): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        return ! $committee->isRevoked() && $this->isChair($user, $committee);
    }

    /** Schedule/edit meetings, take attendance, write minutes: chair, co-chair, secretary or catalog admin. */
    public function canManageMeetings(User $user, Committee $committee): bool
    {
        if ($committee->isRevoked()) {
            return false;
        }
        if ($this->isAdmin($user)) {
            return true;
        }
        $s = $this->standing($user, $committee);

        return $s['head'] || $s['co_chair'] || $s['secretary'];
    }

    /** Any seat holder may add documents to the committee repository (frozen once revoked, except for admins). */
    public function canUploadDocuments(User $user, Committee $committee): bool
    {
        return $this->isAdmin($user) || (! $committee->isRevoked() && $this->isMember($user, $committee));
    }

    /**
     * Who may rate a member's committee work on their IPCR. Nobody rates themselves. Catalog / faculty-loading
     * admins may rate anyone; otherwise it is the chair or co-chair of the member's committee (or its parent),
     * and a sub-committee's own chair is rated only by the PARENT committee's chair.
     */
    public function canRateAssignment(User $rater, FacultyCommitteeAssignment $assignment): bool
    {
        if ($rater->id === $assignment->user_id) {
            return false;
        }
        if ($this->isAdmin($rater)) {
            return true;
        }

        $committee = Committee::find($assignment->committee_id);
        if (! $committee) {
            return false;
        }

        $targetIsChair = in_array($assignment->role, ['chairperson', 'co_chair'], true);
        if ($committee->parent_committee_id && $targetIsChair) {
            $parent = Committee::find($committee->parent_committee_id);

            return $parent && $this->isChair($rater, $parent);
        }

        return $this->isChair($rater, $committee);
    }

    /** Draft (and edit drafts of) committee issuances: chair, co-chair, secretary, or catalog admin. */
    public function canDraftIssuance(User $user, Committee $committee): bool
    {
        if ($committee->isRevoked()) {
            return false;
        }
        if ($user->isSuperAdmin() || $user->hasPermission('committees.manage')) {
            return true;
        }
        $s = $this->standing($user, $committee);

        return $s['head'] || $s['co_chair'] || $s['secretary'];
    }

    /** Sign + release (direct) or sign + submit for OCD approval: chair or co-chair only. */
    public function canSignIssuance(User $user, Committee $committee): bool
    {
        return ! $committee->isRevoked() && $this->isChair($user, $committee);
    }

    /** Committee ids the user may draft issuances for (set-based; used by list pages). */
    public function issuingCommitteeIds(User $user): array
    {
        $active = Committee::query()->whereNull('revoked_at');

        if ($user->isSuperAdmin() || $user->hasPermission('committees.manage')) {
            return $active->pluck('id')->all();
        }

        $direct = (clone $active)->where(function ($q) use ($user) {
            $q->where('head_id', $user->id)
              ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('committee_user')
                  ->whereColumn('committee_user.committee_id', 'committees.id')
                  ->where('committee_user.user_id', $user->id)
                  ->whereIn('committee_user.role', ['co_chair', 'secretary']));
        })->pluck('id');

        // An officer of a parent committee also covers its sub-committees (matches standing()).
        $children = (clone $active)->whereIn('parent_committee_id', $direct)->pluck('id');

        return $direct->merge($children)->unique()->values()->all();
    }
}
