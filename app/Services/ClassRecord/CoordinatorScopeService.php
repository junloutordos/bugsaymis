<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;

/**
 * Which sections a Homeroom Coordinator manages, resolved exactly as the Weekly Assessment Tracker does
 * (AdvisoryScheduleScopeService::sectionIds(..., 'wat')) so "coordinator" means one thing across WAT and
 * Class Record. A grade-wide coordinator (COORD-* designation) reads every tab of those sections' class records and writes the
 * Setup tab; a section's own adviser (HR_ADV / HR_ACAD) has no class-record access at all.
 */
class CoordinatorScopeService
{
    /** @var array<int, array<int>> */
    private array $readCache = [];

    /** @var array<int, array<int>> */
    private array $writeCache = [];

    public function __construct(private readonly AdvisoryScheduleScopeService $advisoryScope) {}

    /** Sections the user may read as grade-wide coordinator — a section's own adviser has no class-record access. @return array<int> */
    public function sectionIds(User $user): array
    {
        if (isset($this->readCache[$user->id])) {
            return $this->readCache[$user->id];
        }

        $term = $this->currentTerm();

        return $this->readCache[$user->id] = $term ? $this->advisoryScope->sectionIds($user, $term->id, 'wat', gradeWideOnly: true) : [];
    }

    /**
     * Sections whose Setup tab the user may WRITE: those in sectionIds() whose grade-wide coordinator is the user
     * (or someone the user covers in WAT).
     *
     * @return array<int>
     */
    public function writableSectionIds(User $user): array
    {
        if (isset($this->writeCache[$user->id])) {
            return $this->writeCache[$user->id];
        }

        $sectionIds = $this->sectionIds($user);
        $term = $sectionIds === [] ? null : $this->currentTerm();
        if (! $term) {
            return $this->writeCache[$user->id] = [];
        }

        $actingIds = array_map('intval', $user->actingIds('wat'));

        return $this->writeCache[$user->id] = $this->advisoryScope->coordinatorUserIdsBySection($term->id, $sectionIds)
            ->filter(fn ($coordinatorId) => in_array((int) $coordinatorId, $actingIds, true))
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function isCoordinator(User $user): bool
    {
        return $this->sectionIds($user) !== [];
    }

    /** Read access: the grade-wide coordinator only. */
    public function isCoordinatorOf(User $user, ClassRecord $classRecord): bool
    {
        return $this->inScope($classRecord, $this->sectionIds($user));
    }

    /** Setup write access: grade-wide coordinator only. */
    public function canWriteSetupOf(User $user, ClassRecord $classRecord): bool
    {
        return $this->inScope($classRecord, $this->writableSectionIds($user));
    }

    private function inScope(ClassRecord $classRecord, array $sectionIds): bool
    {
        return $classRecord->section_id
            && ! $classRecord->isArchived()
            && $classRecord->isCurrentSchoolYear()
            && in_array((int) $classRecord->section_id, $sectionIds, true);
    }

    private function currentTerm(): ?AcademicTerm
    {
        $sy = SchoolYear::where('is_current', true)->first();

        return $sy ? AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first() : null;
    }
}
