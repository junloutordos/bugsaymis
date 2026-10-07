<?php

namespace App\Services\SCM;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;

/**
 * Section scope for SCM packets. A packet belongs to a school year, so scope is resolved from THAT year's
 * academic term (not whatever year is "current" today) — the Q4 meeting often runs after the registrar has
 * already switched the current school year. Passing no year means the current school year.
 */
class ScmAccess
{
    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
    ) {
    }

    public function visibleSectionIds(User $user, ?int $schoolYearId = null): ?array
    {
        if ($user->isSuperAdmin() || $user->hasPermission('scm.packet.view-all')) {
            return null;
        }
        if (! $user->hasPermission('scm.packet.view')) {
            return [];
        }

        $termId = $this->termId($schoolYearId);

        return $termId === null ? [] : array_map('intval', $this->roster->scopedSectionIds($user, $termId));
    }

    public function canViewSection(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        $ids = $this->visibleSectionIds($user, $schoolYearId);

        return $ids === null || in_array($sectionId, $ids, true);
    }

    public function canEditSection(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->hasPermission('scm.packet.edit')) {
            return false;
        }

        $termId = $this->termId($schoolYearId);

        return $termId !== null && in_array($sectionId, $this->scope->directAdvisorySectionIds($user, $termId), true);
    }


    /** Adviser of the section, Administrator, or SSD Chief (identified by `scm.packet.lock`, per SCMPermissionSeeder). */
    public function canOverrideSection(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        return $user->isSuperAdmin()
            || ($user->hasPermission('scm.packet.lock') && $this->canViewSection($user, $sectionId, $schoolYearId))
            || $this->canEditSection($user, $sectionId, $schoolYearId);
    }

    /** The academic term whose advisory assignments define scope for a school year (its current term, else its latest). */
    private function termId(?int $schoolYearId): ?int
    {
        $schoolYearId ??= $this->roster->currentSchoolYear()->id;

        return AcademicTerm::where('school_year_id', $schoolYearId)
            ->orderByDesc('is_current')->orderByDesc('end_date')->value('id');
    }
}
