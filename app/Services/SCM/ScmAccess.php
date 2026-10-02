<?php

namespace App\Services\SCM;

use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;

class ScmAccess
{
    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
    ) {
    }

    public function visibleSectionIds(User $user): ?array
    {
        if ($user->isSuperAdmin() || $user->hasPermission('scm.packet.view-all')) {
            return null;
        }
        if (! $user->hasPermission('scm.packet.view')) {
            return [];
        }

        return $this->scopedSectionIds($user);
    }

    public function canViewSection(User $user, int $sectionId): bool
    {
        $ids = $this->visibleSectionIds($user);

        return $ids === null || in_array($sectionId, $ids, true);
    }

    /** Sections the user can see through their advisory assignments (adviser + grade-wide coordinator range). */
    private function scopedSectionIds(User $user): array
    {
        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        return array_map('intval', $this->roster->scopedSectionIds($user, $term->id));
    }

    public function canEditSection(User $user, int $sectionId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->hasPermission('scm.packet.edit')) {
            return false;
        }

        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        return in_array($sectionId, $this->scope->directAdvisorySectionIds($user, $term->id), true);
    }
}
