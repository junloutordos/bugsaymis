<?php

namespace App\Services\ClassRecord;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\PerformanceManagement\IPCRWorkflowService;

/**
 * Who may open Plotting Monitoring and which sections they see: class-records administrators and the Assistant CID Chief for
 * Academic Affairs see every section; a Homeroom Coordinator sees their own. Used by the page and by Dyna so they never disagree.
 */
class WatPlottingAccess
{
    public function __construct(
        private readonly WatPlottingMonitorService $monitor,
        private readonly AdvisoryScheduleScopeService $advisoryScope,
    ) {}

    public function currentSchoolYear(): ?SchoolYear
    {
        return SchoolYear::where('is_current', true)->first();
    }

    /** @return array{all:bool,section_ids:?array,sections:array}|null null when the person has no access to Plotting Monitoring */
    public function forUser(User $user, SchoolYear $sy): ?array
    {
        $all = $user->hasPermission('class-records.admin') || $this->isAcidaa($user, $sy->id);
        $homerooms = null;
        if (! $all) {
            $term = AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first();
            $homerooms = $term ? $this->advisoryScope->sectionIds($user, $term->id, 'wat') : [];
            if ($homerooms === []) {
                return null;
            }
        }

        return ['all' => $all, 'section_ids' => $this->monitor->scopeSectionIds($homerooms, $sy->id), 'sections' => $this->sections($sy, $homerooms)];
    }

    /** Every section of the school year (for campus-wide viewers who are not coordinators). */
    public function everySection(SchoolYear $sy): array
    {
        return ['all' => true, 'section_ids' => null, 'sections' => $this->sections($sy, null)];
    }

    private function sections(SchoolYear $sy, ?array $homerooms): array
    {
        return Section::where('sectionname', 'not like', 'SCI-%')->where('sectionname', 'not like', 'ELEC-%')
            ->where(fn ($q) => $q->where('syid', $sy->id)->orWhere('school_year_id', $sy->id))
            ->when($homerooms !== null, fn ($q) => $q->whereIn('id', $homerooms))
            ->orderBy('levelid')->orderBy('sectionname')->get(['id', 'sectionname', 'levelid'])
            ->map(fn ($s) => ['id' => $s->id, 'label' => "Grade {$s->levelid} {$s->sectionname}", 'level' => (int) $s->levelid])->values()->all();
    }

    public function isAcidaa(User $user, int $schoolYearId): bool
    {
        $designationIds = Designation::whereIn('code', IPCRWorkflowService::ACIDAA_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId)->where('user_id', $user->id)->exists();
    }
}
