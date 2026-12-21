<?php

namespace App\Services\FacultyLoading;

use App\Models\Committee;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use Illuminate\Support\Facades\Auth;

/**
 * Keeps a committee's per-term faculty_committee_assignments rows in sync
 * with the Data Management roster (committees.members()/head_id) so
 * Faculty Loading and Performance Management always operate on the same
 * current roster, instead of drifting apart via the old manual,
 * additive-only "Sync to Term" button.
 */
class CommitteeRosterService
{
    public function __construct(
        private readonly LoadComputationService $loads,
        private readonly \App\Services\PerformanceManagement\CommitteeIpcrSyncService $ipcrSync = new \App\Services\PerformanceManagement\CommitteeIpcrSyncService(),
    ) {}

    /**
     * Reconcile one committee (and its sub-committees) for a given term:
     * create assignments for anyone newly on the DM roster, deactivate
     * (never delete — preserves rating/accomplishment history) assignments
     * for anyone no longer on it, and keep the chairperson role in sync
     * with committees.head_id. Skips faculty whose load record is locked
     * for the term, matching the safety rail FL's own manual edits use.
     */
    public function reconcileCommitteeRoster(Committee $committee, int $schoolYearId, int $termId): array
    {
        $committee->loadMissing(['members', 'subCommittees.members']);

        $result = ['created' => 0, 'deactivated' => 0, 'role_updated' => 0, 'skipped_locked' => 0];

        $this->reconcileOne($committee, $schoolYearId, $termId, $result);

        foreach ($committee->subCommittees as $sub) {
            $this->reconcileOne($sub, $schoolYearId, $termId, $result);
        }

        return $result;
    }

    /**
     * A seat keeps its own copy of the committee's name (and its load line "Name (role)"), made when the seat was
     * created, so a renamed committee must refresh them or members' loads and IPCR labels keep the old spelling.
     * IPCR function labels follow the seat's name on the next IPCR sync.
     *
     * @return int seats whose name copy changed
     */
    public function refreshNameCopies(int $committeeId, string $name): int
    {
        $changed = 0;

        // Compared here, not in SQL: MySQL's text comparison ignores case, so "AWARDS" != "Awards" is false there.
        FacultyCommitteeAssignment::where('committee_id', $committeeId)
            ->get()
            ->filter(fn (FacultyCommitteeAssignment $seat) => $seat->committee_name !== $name)
            ->each(function (FacultyCommitteeAssignment $seat) use ($name, &$changed) {
                $seat->update(['committee_name' => $name]);
                if ($seat->load_assignment_id) {
                    LoadAssignment::where('id', $seat->load_assignment_id)->update(['description' => "{$name} ({$seat->role})"]);
                }
                $changed++;
            });

        return $changed;
    }

    /**
     * Convenience wrapper called right after a committee's DM roster is
     * edited (from either the DM or PMS catalog editor — both write to the
     * same committees/committee_user rows): reconciles the *current*
     * academic term only. No-ops quietly if no term is marked current —
     * a committee save must never fail because of that.
     */
    public function reconcileCurrentTerm(Committee $committee): void
    {
        $currentTerm = AcademicTerm::where('is_current', true)->first();
        if (! $currentTerm) return;

        $this->reconcileCommitteeRoster($committee, $currentTerm->school_year_id, $currentTerm->id);
    }

    /**
     * Ends every active seat of a committee for the current term (revoke / amend / carry-over): the assignment goes
     * inactive, its load row is removed and each member's Employee Function + IPCR items are re-synced. History is
     * kept (nothing is deleted). Works even when a member's load is locked: the seat still ends; only the locked load
     * sheet is left untouched.
     */
    public function deactivateCommitteeSeats(Committee $committee): int
    {
        $term = AcademicTerm::where('is_current', true)->first();
        if (! $term) {
            return 0;
        }

        $count = 0;
        FacultyCommitteeAssignment::where('committee_id', $committee->id)
            ->where('academic_term_id', $term->id)
            ->where('status', 'active')
            ->get()
            ->each(function (FacultyCommitteeAssignment $assignment) use (&$count) {
                $this->deactivate($assignment, respectLock: true);
                $count++;
            });

        return $count;
    }

    private function reconcileOne(Committee $committee, int $schoolYearId, int $termId, array &$result): void
    {
        $term = AcademicTerm::find($termId);

        // A revoked committee, a seasonal one outside its season, or a school-year one from another school year holds
        // no seats: everyone is deactivated below and nobody is created. Likewise a member whose term dates don't cover
        // today is not on the roster for now (dates are kept, so they come back on their start date).
        $holdsSeats = ! $term || $committee->holdsSeatsIn($term);
        $today      = now()->toDateString();
        $activeMembers = $holdsSeats
            ? $committee->members->filter(fn ($m) => ($m->pivot->term_starts_at === null || substr((string) $m->pivot->term_starts_at, 0, 10) <= $today)
                && ($m->pivot->term_ends_at === null || substr((string) $m->pivot->term_ends_at, 0, 10) >= $today))->values()
            : collect();
        $headSeated = $holdsSeats && $committee->head_id;

        $rosterUserIds = $activeMembers->pluck('id')->all();
        if ($headSeated) {
            $rosterUserIds[] = $committee->head_id;
        }
        $rosterUserIds = array_values(array_unique($rosterUserIds));

        if ($headSeated) {
            $this->createIfMissing($committee, $committee->head_id, 'chairperson', $schoolYearId, $termId, $result);
        }
        foreach ($activeMembers as $member) {
            if ($member->id === $committee->head_id) continue;
            $memberRole = in_array($member->pivot->role ?? 'member', ['secretary', 'co_chair'], true)
                ? $member->pivot->role
                : 'member';
            $this->createIfMissing($committee, $member->id, $memberRole, $schoolYearId, $termId, $result, $member->pivot->load_units_override ?? null);
        }

        // Deactivate anyone with an active assignment who is no longer on the roster.
        FacultyCommitteeAssignment::where('committee_id', $committee->id)
            ->where('academic_term_id', $termId)
            ->where('status', 'active')
            ->whereNotIn('user_id', $rosterUserIds)
            ->get()
            ->each(function (FacultyCommitteeAssignment $assignment) use (&$result) {
                if ($this->isLocked($assignment->user_id, $assignment->academic_term_id)) {
                    $result['skipped_locked']++;
                    return;
                }
                $this->deactivate($assignment);
                $result['deactivated']++;
            });

        // Keep member roles in sync with the DM catalog roster:
        // chairperson is derived from committees.head_id; co_chair/secretary
        // come from the committee_user pivot's own `role` column.
        $pivotRoleByUserId = $committee->members->mapWithKeys(
            fn ($m) => [$m->id => (in_array($m->pivot->role ?? 'member', ['secretary', 'co_chair'], true) ? $m->pivot->role : 'member')]
        );
        $pivotLoadOverrideByUserId = $committee->members->mapWithKeys(
            fn ($m) => [$m->id => $m->pivot->load_units_override ?? null]
        );

        FacultyCommitteeAssignment::where('committee_id', $committee->id)
            ->where('academic_term_id', $termId)
            ->where('status', 'active')
            ->whereIn('user_id', $rosterUserIds)
            ->get()
            ->each(function (FacultyCommitteeAssignment $assignment) use ($committee, $pivotRoleByUserId, $pivotLoadOverrideByUserId, &$result) {
                $shouldBeChair = $assignment->user_id === $committee->head_id;
                $isChairRole   = $assignment->role === 'chairperson';
                $override      = $pivotLoadOverrideByUserId->get($assignment->user_id);

                if ($shouldBeChair && ! $isChairRole && $assignment->role !== 'co_chair') {
                    $this->updateRole($assignment, $committee, 'chairperson', $result, $override);
                    return;
                }

                if (! $shouldBeChair && $isChairRole) {
                    $targetRole = $pivotRoleByUserId->get($assignment->user_id, 'member');
                    $this->updateRole($assignment, $committee, $targetRole, $result, $override);
                    return;
                }

                if (! $shouldBeChair) {
                    $targetRole = $pivotRoleByUserId->get($assignment->user_id, 'member');
                    if ($targetRole !== $assignment->role || $override !== null) {
                        $this->updateRole($assignment, $committee, $targetRole, $result, $override);
                    }
                }
            });
    }

    private function createIfMissing(Committee $committee, int $userId, string $role, int $schoolYearId, int $termId, array &$result, ?float $loadUnitsOverride = null): void
    {
        $exists = FacultyCommitteeAssignment::where('user_id', $userId)
            ->where('academic_term_id', $termId)
            ->where('committee_id', $committee->id)
            ->where('status', 'active')
            ->exists();

        if ($exists) return;

        if ($this->isLocked($userId, $termId)) {
            $result['skipped_locked']++;
            return;
        }

        $loadUnits = $loadUnitsOverride ?? $committee->loadUnitsFor($role);

        // Only create a LoadAssignment row when this assignment actually
        // carries a unit load. A zero-unit committee role has nothing to
        // reflect on the Faculty Load sheet, and leaving it out here keeps
        // EmployeeFunctionSyncService from having a permanent source to
        // re-derive from — otherwise a manually deleted Employee Function
        // for this committee silently reappears the next time the roster
        // is touched (see updateRole()/deactivate() for the symmetric case).
        $la = null;
        if ($loadUnits > 0) {
            $load = $this->loads->findOrCreateFacultyLoad($userId, $schoolYearId, $termId);
            $la = LoadAssignment::create([
                'faculty_load_id'  => $load->id,
                'user_id'          => $userId,
                'school_year_id'   => $schoolYearId,
                'academic_term_id' => $termId,
                'assignment_type'  => 'committee',
                'load_units'       => $loadUnits,
                'description'      => "{$committee->name} ({$role})",
                'created_by'       => Auth::id(),
            ]);
            $this->loads->syncLoad($load);
        }

        FacultyCommitteeAssignment::create([
            'user_id'            => $userId,
            'school_year_id'     => $schoolYearId,
            'academic_term_id'   => $termId,
            'committee_id'       => $committee->id,
            'committee_name'     => $committee->name,
            'role'               => $role,
            'load_units'         => $loadUnits,
            'status'             => 'active',
            'load_assignment_id' => $la?->id,
        ]);

        $this->ipcrSync->syncForUser(\App\Models\User::findOrFail($userId));
        $result['created']++;
    }

    private function updateRole(FacultyCommitteeAssignment $assignment, Committee $committee, string $newRole, array &$result, ?float $loadUnitsOverride = null): void
    {
        if ($this->isLocked($assignment->user_id, $assignment->academic_term_id)) {
            $result['skipped_locked']++;
            return;
        }

        $loadUnits = $loadUnitsOverride ?? $committee->loadUnitsFor($newRole);
        $assignment->update(['role' => $newRole, 'load_units' => $loadUnits]);

        // Keep the LoadAssignment row's existence symmetric with load_units
        // — mirrors createIfMissing()'s creation gate above.
        $hasUnits = $loadUnits > 0;

        if ($assignment->load_assignment_id && ! $hasUnits) {
            LoadAssignment::destroy($assignment->load_assignment_id);
            $assignment->update(['load_assignment_id' => null]);
        } elseif ($assignment->load_assignment_id && $hasUnits) {
            LoadAssignment::where('id', $assignment->load_assignment_id)->update([
                'load_units'  => $loadUnits,
                'description' => "{$committee->name} ({$newRole})",
            ]);
        } elseif (! $assignment->load_assignment_id && $hasUnits) {
            $load = $this->loads->findOrCreateFacultyLoad($assignment->user_id, $assignment->school_year_id, $assignment->academic_term_id);
            $newLa = LoadAssignment::create([
                'faculty_load_id'  => $load->id,
                'user_id'          => $assignment->user_id,
                'school_year_id'   => $assignment->school_year_id,
                'academic_term_id' => $assignment->academic_term_id,
                'assignment_type'  => 'committee',
                'load_units'       => $loadUnits,
                'description'      => "{$committee->name} ({$newRole})",
                'created_by'       => Auth::id(),
            ]);
            $assignment->update(['load_assignment_id' => $newLa->id]);
        }

        $load = FacultyLoad::where('user_id', $assignment->user_id)
            ->where('academic_term_id', $assignment->academic_term_id)
            ->first();
        if ($load) {
            $this->loads->syncLoad($load);
        }
        $this->ipcrSync->syncForUser(\App\Models\User::findOrFail($assignment->user_id));

        $result['role_updated']++;
    }

    private function deactivate(FacultyCommitteeAssignment $assignment, bool $respectLock = false): void
    {
        $laId   = $assignment->load_assignment_id;
        $userId = $assignment->user_id;
        $termId = $assignment->academic_term_id;

        $assignment->update(['status' => 'inactive']);

        $locked = $respectLock && $this->isLocked($userId, $termId);
        if ($laId && ! $locked) {
            LoadAssignment::destroy($laId);
        }

        $load = FacultyLoad::where('user_id', $userId)->where('academic_term_id', $termId)->first();
        if ($load && ! $locked) {
            $this->loads->syncLoad($load);
        }
        $this->ipcrSync->syncForUser(\App\Models\User::findOrFail($userId));
    }

    private function isLocked(int $userId, int $termId): bool
    {
        return (bool) FacultyLoad::where('user_id', $userId)
            ->where('academic_term_id', $termId)
            ->value('is_locked');
    }
}
