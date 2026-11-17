<?php

namespace App\Services\SCM;

use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;

/**
 * Section scope and workflow powers for SCM packets. A packet belongs to a school year, so scope is resolved from
 * THAT year's academic term (not whatever year is "current" today).
 *
 * Powers follow offices, not RBAC roles (see ScmOrgDirectory):
 *  - adviser            edit/submit their own section
 *  - grade coordinator  view their grade range; CHECK it (never a section they advise themselves)
 *  - ACIDs, CID Chief, SSD Chief, division chiefs   view every section (read-only)
 *  - SSD Chief          LOCK; Administrator UNLOCK
 *  - scm.packet.check / scm.packet.lock holders (Registrar, CID Chief role, Administrator) keep those powers too
 */
class ScmAccess
{
    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
        private ScmOrgDirectory $org,
    ) {
    }

    public function visibleSectionIds(User $user, ?int $schoolYearId = null): ?array
    {
        if ($user->isSuperAdmin() || $user->hasPermission('scm.packet.view-all') || $this->isReviewer($user, $schoolYearId)) {
            return null;
        }
        if (! $user->hasPermission('scm.packet.view')) {
            return [];
        }

        $termId = $this->org->termId($schoolYearId);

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

        $termId = $this->org->termId($schoolYearId);

        return $termId !== null && in_array($sectionId, $this->scope->directAdvisorySectionIds($user, $termId), true);
    }

    /** Adviser of the section, Administrator, or SSD Chief (lock permission or SSD office, per canLock). */
    public function canOverrideSection(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        return $user->isSuperAdmin()
            || $this->canLock($user, $sectionId, $schoolYearId)
            || $this->canEditSection($user, $sectionId, $schoolYearId);
    }

    /** Offices that review every section: the ACIDs, CID Chief, SSD Chief and any division chief. */
    public function isReviewer(User $user, ?int $schoolYearId = null): bool
    {
        $termId = $this->org->termId($schoolYearId);

        return $this->org->holdsAny($user, ScmOrgDirectory::REVIEWER_DESIGNATIONS, $termId)
            || $this->org->isDivisionChief($user)
            || in_array($user->id, $this->org->holdersByCategory('SCO', $termId), true)     // Student Conduct Officers sign every section of their grades
            || ScmSignatory::where('user_id', $user->id)->exists();                          // so does anyone linked as a signatory in Settings
    }

    /** Check (and return-to-adviser): check-permission holders, or the section's grade coordinator. */
    public function canCheck(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        if ($user->hasPermission('scm.packet.check')) {
            return $this->canViewSection($user, $sectionId, $schoolYearId);
        }

        $termId = $this->org->termId($schoolYearId);

        return $termId !== null
            && $this->org->coordinatorUserId($sectionId, $termId) === $user->id
            && ! in_array($sectionId, $this->scope->directAdvisorySectionIds($user, $termId), true);   // never check your own advisory
    }

    /** Lock: lock-permission holders, or the SSD Chief (designation or division chief). */
    public function canLock(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        if ($user->hasPermission('scm.packet.lock')) {
            return $this->canViewSection($user, $sectionId, $schoolYearId);
        }

        return $this->org->holdsAny($user, ['SSD-Chief'], $this->org->termId($schoolYearId))
            || $this->org->isDivisionChief($user, 'SSD');
    }

    /** Release locked grades to students: Registrar / CID Chief / Administrator (permission), or the SSD Chief who locks. */
    public function canRelease(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        if ($user->hasPermission('scm.packet.release')) {
            return $this->canViewSection($user, $sectionId, $schoolYearId);
        }

        return $this->org->holdsAny($user, ['SSD-Chief'], $this->org->termId($schoolYearId))
            || $this->org->isDivisionChief($user, 'SSD');
    }
}
