<?php

namespace App\Services\FacultyLoading;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use Illuminate\Support\Collection;

class AdvisoryScheduleScopeService
{
    /** @return Collection<int, int> Adviser user IDs keyed by section ID — for formatting the name via PersonNameFormatter. */
    public function adviserUserIdsBySection(int $academicTermId, array|Collection $sectionIds): Collection
    {
        $sectionIds = collect($sectionIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($sectionIds->isEmpty()) {
            return collect();
        }

        $base = LoadAssignment::with(['designation.category'])
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->whereHas('designation', fn ($query) => $query
                ->where('is_active', true)
                ->where(function ($sectionQuery) use ($sectionIds) {
                    $sectionQuery->whereIn('section_id', $sectionIds)
                        ->orWhereNull('section_id');
                })
                ->whereHas('category', fn ($categoryQuery) => $categoryQuery
                    ->whereIn('code', ['HR_ADV', 'HR_ACAD'])))
            ->where(function ($query) use ($sectionIds) {
                $query->whereIn('section_id', $sectionIds)
                    ->orWhereHas('designation', fn ($designationQuery) => $designationQuery
                        ->whereIn('section_id', $sectionIds));
            })
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (LoadAssignment $assignment) {
                $sectionId = $assignment->designation?->section_id ?? $assignment->section_id;

                return $sectionId && $assignment->user_id
                    ? [(int) $sectionId => (int) $assignment->user_id]
                    : [];
            });

        $gradeWide = $this->gradeWideCoordinatorAssignments($academicTermId, $sectionIds)
            ->map(fn (LoadAssignment $a) => (int) $a->user_id);

        // Collection::merge() treats numeric keys (section IDs) as a list and
        // renumbers/appends instead of preserving them as a map — union()
        // keeps keyed values intact, and listing the grade-wide coordinator
        // first makes it win on any key collision with the per-section base.
        return $gradeWide->union($base);
    }

    /** @return Collection<int, string> Adviser names keyed by section ID. */
    public function adviserNamesBySection(int $academicTermId, array|Collection $sectionIds): Collection
    {
        $sectionIds = collect($sectionIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($sectionIds->isEmpty()) {
            return collect();
        }

        $base = LoadAssignment::with(['faculty:id,name', 'designation.category'])
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->whereHas('designation', fn ($query) => $query
                ->where('is_active', true)
                ->where(function ($sectionQuery) use ($sectionIds) {
                    $sectionQuery->whereIn('section_id', $sectionIds)
                        ->orWhereNull('section_id');
                })
                ->whereHas('category', fn ($categoryQuery) => $categoryQuery
                    ->whereIn('code', ['HR_ADV', 'HR_ACAD'])))
            ->where(function ($query) use ($sectionIds) {
                $query->whereIn('section_id', $sectionIds)
                    ->orWhereHas('designation', fn ($designationQuery) => $designationQuery
                        ->whereIn('section_id', $sectionIds));
            })
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (LoadAssignment $assignment) {
                $sectionId = $assignment->designation?->section_id ?? $assignment->section_id;

                return $sectionId && $assignment->faculty
                    ? [(int) $sectionId => $assignment->faculty->name]
                    : [];
            });

        $gradeWide = $this->gradeWideCoordinatorAssignments($academicTermId, $sectionIds)
            ->map(fn (LoadAssignment $a) => $a->faculty?->name)
            ->filter();

        // See adviserUserIdsBySection() — union(), not merge(), to preserve
        // numeric section-ID keys and let the grade-wide coordinator win on
        // collision with the per-section base.
        return $gradeWide->union($base);
    }

    /**
     * @return Collection<int, string> Adviser names keyed by section ID —
     * SECTION-SPECIFIC ONLY, unlike adviserNamesBySection(). Deliberately
     * does NOT fold in gradeWideCoordinatorAssignments(): that "coordinator
     * wins" behavior is correct for the WAT print signatory (captioned
     * "Homeroom Coordinator"), but wrong for the Class Schedule calendar/
     * print, which labels this plain "Adviser" — the specific HR_ADV/HR_ACAD
     * designee who actually runs that one section's homeroom period, not
     * the grade-wide oversight role. Use this method for Class Schedule;
     * keep using adviserNamesBySection() for WAT.
     */
    public function sectionAdviserNamesBySection(int $academicTermId, array|Collection $sectionIds): Collection
    {
        $sectionIds = collect($sectionIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($sectionIds->isEmpty()) {
            return collect();
        }

        return LoadAssignment::with(['faculty:id,name', 'designation.category'])
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->whereHas('designation', fn ($query) => $query
                ->where('is_active', true)
                ->where(function ($sectionQuery) use ($sectionIds) {
                    $sectionQuery->whereIn('section_id', $sectionIds)
                        ->orWhereNull('section_id');
                })
                ->whereHas('category', fn ($categoryQuery) => $categoryQuery
                    ->whereIn('code', ['HR_ADV', 'HR_ACAD'])))
            ->where(function ($query) use ($sectionIds) {
                $query->whereIn('section_id', $sectionIds)
                    ->orWhereHas('designation', fn ($designationQuery) => $designationQuery
                        ->whereIn('section_id', $sectionIds));
            })
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (LoadAssignment $assignment) {
                $sectionId = $assignment->designation?->section_id ?? $assignment->section_id;

                return $sectionId && $assignment->faculty
                    ? [(int) $sectionId => $assignment->faculty->name]
                    : [];
            });
    }

    /**
     * Section-specific HR_ADV/HR_ACAD adviser user ids only, keyed by section id — the id twin of
     * sectionAdviserNamesBySection(). Unlike adviserUserIdsBySection() it never folds in the
     * grade-wide homeroom coordinator, so it names the person who actually advises that section.
     *
     * @return Collection<int, int>
     */
    public function sectionAdviserUserIdsBySection(int $academicTermId, array|Collection $sectionIds): Collection
    {
        $sectionIds = collect($sectionIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($sectionIds->isEmpty()) {
            return collect();
        }

        return LoadAssignment::with(['designation.category'])
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->whereHas('designation', fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('section_id', $sectionIds)
                ->whereHas('category', fn ($categoryQuery) => $categoryQuery
                    ->whereIn('code', ['HR_ADV', 'HR_ACAD'])))
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (LoadAssignment $a) => $a->user_id
                ? [(int) $a->designation->section_id => (int) $a->user_id]
                : []);
    }

    /**
     * The grade-range homeroom coordinator's user id for each section (a single COORD-HRG7&8 holder covers every G7
     * and G8 section). Same matching as the WAT print signatory.
     *
     * @return Collection<int, int> user ids keyed by section id
     */
    public function coordinatorUserIdsBySection(int $academicTermId, array|Collection $sectionIds): Collection
    {
        $ids = collect($sectionIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        return $this->gradeWideCoordinatorAssignments($academicTermId, $ids)
            ->map(fn (LoadAssignment $assignment) => (int) $assignment->user_id);
    }

    /**
     * Grade-wide COORD-* coordinator assignments applicable to the given
     * sections, keyed by section ID — e.g. a single "COORD-HRG7&8" holder
     * covers every G7 and G8 section with ONE designation, instead of one
     * per section. Mirrors the grade-matching sectionIds() already uses for
     * WAT *access* (via coordinatorGrades()), extended to also resolve the
     * WAT *print signatory* — which previously only matched a section's own
     * per-section HR_ADV/HR_ACAD adviser designation, so a grade-wide
     * coordinator's name never surfaced there even though they already had
     * access. Wins over the section's own adviser when both exist — this is
     * the established, correct source of truth in this school; do NOT
     * reintroduce a parallel per-section "coordinator" concept/designation
     * for the same purpose (see feedback_laravel_gotchas / project memory
     * for why the previous attempt at that was reverted).
     *
     * @param Collection<int, int> $sectionIds
     * @return Collection<int, LoadAssignment>
     */
    private function gradeWideCoordinatorAssignments(int $academicTermId, Collection $sectionIds): Collection
    {
        $sectionGrades = Section::whereIn('id', $sectionIds)->pluck('levelid', 'id');
        if ($sectionGrades->isEmpty()) {
            return collect();
        }

        $candidates = LoadAssignment::with(['faculty:id,name', 'designation'])
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->whereHas('designation', fn ($query) => $query
                ->where('is_active', true)
                ->whereNull('section_id'))
            ->orderBy('id')
            ->get();

        $bySection = [];
        foreach ($candidates as $assignment) {
            $grades = $this->coordinatorGrades($assignment);
            if (! $grades) {
                continue;
            }
            foreach ($sectionGrades as $sectionId => $grade) {
                if (in_array((int) $grade, $grades, true)) {
                    $bySection[(int) $sectionId] = $assignment;
                }
            }
        }

        return collect($bySection);
    }

    /**
     * Section-specific HR_ADV/HR_ACAD designations only — deliberately
     * excludes the grade-wide COORD-* widening that sectionIds() folds in
     * for oversight purposes. Used by "My Advisory" (RosterService::
     * myAdvisorySections()), which must show only the section(s) the user is
     * literally the assigned adviser of, not every section a grade-wide
     * coordinator can also see for review.
     *
     * Pass $delegationModule to also include the sections of people $user currently
     * covers in that module (Access Control → Delegations).
     *
     * @return array<int>
     */
    public function directAdvisorySectionIds(User $user, int $academicTermId, ?string $delegationModule = null): array
    {
        return $this->assignments($user, $academicTermId, $delegationModule)
            ->filter(fn (LoadAssignment $assignment) => in_array(
                $assignment->designation?->category?->code,
                ['HR_ADV', 'HR_ACAD'],
                true,
            ))
            ->map(fn (LoadAssignment $assignment) => $assignment->designation?->section_id ?? $assignment->section_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Pass $delegationModule to also include the sections of people $user currently
     * covers in that module (Access Control → Delegations); omitted = the user's own only.
     *
     * @return array<int>
     */
    public function sectionIds(User $user, int $academicTermId, ?string $delegationModule = null, bool $gradeWideOnly = false): array
    {
        $term = AcademicTerm::find($academicTermId);
        if (! $term) {
            return [];
        }

        $assignments = $this->assignments($user, $academicTermId, $delegationModule);

        // A section's own adviser (HR_ADV / HR_ACAD) — left out when only the grade-wide coordinator is wanted.
        $sectionIds = $gradeWideOnly
            ? collect()
            : $assignments
                ->filter(fn (LoadAssignment $assignment) => in_array(
                    $assignment->designation?->category?->code,
                    ['HR_ADV', 'HR_ACAD'],
                    true,
                ))
                ->map(fn (LoadAssignment $assignment) => $assignment->designation?->section_id ?? $assignment->section_id)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->toBase();

        $grades = $assignments
            ->map(fn (LoadAssignment $assignment) => $this->coordinatorGrades($assignment))
            ->flatten()
            ->unique()
            ->values();

        if ($grades->isNotEmpty()) {
            $sectionIds = $sectionIds->merge(
                Section::query()
                    ->where('school_year_id', $term->school_year_id)
                    ->where('is_active', true)
                    ->whereIn('levelid', $grades)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
            );
        }

        return $sectionIds->unique()->sort()->values()->all();
    }

    /**
     * Whether $user is a Homeroom Coordinator / adviser of $sectionId in ANY academic term of the
     * given school year (a class record belongs to a school year, not one semester).
     */
    public function coordinatesSection(User $user, ?int $schoolYearId, ?int $sectionId, ?string $delegationModule = null, bool $gradeWideOnly = false): bool
    {
        if (! $schoolYearId || ! $sectionId) {
            return false;
        }

        $termIds = AcademicTerm::where('school_year_id', $schoolYearId)->pluck('id');
        foreach ($termIds as $termId) {
            if (in_array((int) $sectionId, $this->sectionIds($user, (int) $termId, $delegationModule, $gradeWideOnly), true)) {
                return true;
            }
        }

        return false;
    }

    public function hasCurrentScope(User $user, ?string $delegationModule = null): bool
    {
        $termId = AcademicTerm::where('is_current', true)->value('id');

        return $termId ? $this->sectionIds($user, (int) $termId, $delegationModule) !== [] : false;
    }

    /** @return array<int> */
    public function termIds(User $user): array
    {
        return LoadAssignment::with(['designation.category'])
            ->where('user_id', $user->id)
            ->whereNotNull('designation_id')
            ->get()
            ->filter(fn (LoadAssignment $assignment) => in_array(
                $assignment->designation?->category?->code,
                ['HR_ADV', 'HR_ACAD'],
                true,
            ) || $this->coordinatorGrades($assignment) !== [])
            ->pluck('academic_term_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return Collection<int, LoadAssignment> */
    private function assignments(User $user, int $academicTermId, ?string $delegationModule = null): Collection
    {
        // Own designations, plus those of anyone the user currently covers in $delegationModule.
        $userIds = $delegationModule !== null ? $user->actingIds($delegationModule) : [(int) $user->id];

        return LoadAssignment::with(['designation.category'])
            ->whereIn('user_id', $userIds)
            ->where('academic_term_id', $academicTermId)
            ->whereNotNull('designation_id')
            ->get();
    }

    /** @return array<int> */
    private function coordinatorGrades(LoadAssignment $assignment): array
    {
        $designation = $assignment->designation;

        // A designation tied to one specific section (HRA-/HAC-) can never
        // ALSO be a grade-wide "coordinates every section in this range"
        // role — those are mutually exclusive. gradeWideCoordinatorAssignments()
        // already filters to section_id IS NULL before calling this, but the
        // guard stays here too since coordinatorGrades() is also called
        // directly against a user's own assignments in sectionIds()/termIds().
        if (! $designation || $designation->section_id) {
            return [];
        }

        $code = strtoupper((string) $designation->code);
        $name = strtoupper((string) $designation->name);
        $isHrCoordinator = preg_match('/^COORD-(?:HR)?G(?:7|8|9|10|11|12)/', $code) === 1
            || ((str_contains($name, 'HR') || str_contains($name, 'HOMEROOM')) && str_contains($name, 'COORDINATOR'));

        if (! $isHrCoordinator) {
            return [];
        }

        foreach ([$name, $code] as $label) {
            if (preg_match('/G\s*(7|8|9|10|11|12)\s*(?:-|–|—|&|TO)\s*G?\s*(7|8|9|10|11|12)/i', $label, $matches) !== 1) {
                continue;
            }

            $start = (int) $matches[1];
            $end = (int) $matches[2];

            return range(min($start, $end), max($start, $end));
        }

        foreach ([$name, $code] as $label) {
            if (preg_match('/(?:GRADE|G)\s*(12|11|10|9|8|7)\b/i', $label, $matches) === 1) {
                return [(int) $matches[1]];
            }
        }

        return [];
    }
}
