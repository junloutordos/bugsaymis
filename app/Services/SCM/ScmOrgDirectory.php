<?php

namespace App\Services\SCM;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;

/**
 * Who holds which office, from the data the school already maintains: Designations (per academic term) and
 * Division chiefs. SCM authorizes and signs by office, not by RBAC role — the SSD Chief, the ACIDs and the grade
 * coordinators are designations, and a role for each would drift from the Designations module.
 */
class ScmOrgDirectory
{
    /** Offices that review every section's packet (read-only unless they also hold a check/lock power). */
    public const REVIEWER_DESIGNATIONS = ['ACIDAA', 'ACIDSA', 'CID-Chief', 'SSD-Chief'];

    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
    ) {
    }

    /** The academic term whose assignments define offices for a school year (its current term, else its latest). */
    public function termId(?int $schoolYearId): ?int
    {
        $schoolYearId ??= $this->roster->currentSchoolYear()->id;

        return AcademicTerm::where('school_year_id', $schoolYearId)
            ->orderByDesc('is_current')->orderByDesc('end_date')->value('id');
    }

    /** @return list<int> distinct user ids holding the designation code this term */
    public function holders(string $code, ?int $termId): array
    {
        if ($termId === null) {
            return [];
        }

        return LoadAssignment::where('academic_term_id', $termId)
            ->whereHas('designation', fn ($q) => $q->where('code', $code)->where('is_active', true))
            ->orderBy('id')->pluck('user_id')->map(fn ($i) => (int) $i)->unique()->values()->all();
    }

    /** @return list<int> distinct user ids holding any designation of the category (e.g. SCO) this term */
    public function holdersByCategory(string $categoryCode, ?int $termId): array
    {
        if ($termId === null) {
            return [];
        }

        return LoadAssignment::where('academic_term_id', $termId)
            ->whereHas('designation', fn ($q) => $q->where('is_active', true)
                ->whereHas('category', fn ($c) => $c->where('code', $categoryCode)))
            ->orderBy('id')->pluck('user_id')->map(fn ($i) => (int) $i)->unique()->values()->all();
    }

    /** @param list<string> $codes */
    public function holdsAny(User $user, array $codes, ?int $termId): bool
    {
        if ($termId === null) {
            return false;
        }

        return LoadAssignment::where('academic_term_id', $termId)->where('user_id', $user->id)
            ->whereHas('designation', fn ($q) => $q->whereIn('code', $codes)->where('is_active', true))->exists();
    }

    public function divisionChiefId(string $acronym): ?int
    {
        $id = Division::where('acronym', $acronym)->where('status', '<>', 'inactive')->value('division_chief_id');

        return $id ? (int) $id : null;
    }

    public function isDivisionChief(User $user, ?string $acronym = null): bool
    {
        return Division::where('status', '<>', 'inactive')->where('division_chief_id', $user->id)
            ->when($acronym, fn ($q) => $q->where('acronym', $acronym))->exists();
    }

    /** The Registrar, only when exactly one active user holds that role (otherwise it is ambiguous). */
    public function registrarUserId(): ?int
    {
        $ids = User::whereHas('roles', fn ($q) => $q->where('name', 'Registrar'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /** The grade-range homeroom coordinator (COORD-HRG*) covering a section, if any. */
    public function coordinatorUserId(int $sectionId, ?int $termId): ?int
    {
        if ($termId === null) {
            return null;
        }

        $id = $this->scope->coordinatorUserIdsBySection($termId, [$sectionId])->get($sectionId);

        return $id ? (int) $id : null;
    }
}
