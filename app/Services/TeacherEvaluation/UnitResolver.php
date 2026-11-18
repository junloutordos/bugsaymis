<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\PerformanceManagement\IPCRWorkflowService;

/**
 * Teacher → academic unit. Wraps the resolver IPCR/DTR/Leave already use
 * (IPCRWorkflowService::academicUnitHeadFor); never reads subjects.academic_unit_id (not synced).
 */
class UnitResolver
{
    /** @var array<int, ?AcademicUnit> */
    private array $memo = [];

    public function __construct(private IPCRWorkflowService $workflow) {}

    public function unitFor(User $teacher): ?AcademicUnit
    {
        if (array_key_exists($teacher->id, $this->memo)) {
            return $this->memo[$teacher->id];
        }

        // Callers often eager-load a partial user (id,name); the resolver needs academic_unit_id / office_id.
        $full = array_key_exists('academic_unit_id', $teacher->getAttributes()) ? $teacher : (User::find($teacher->id) ?? $teacher);

        $syId = SchoolYear::where('is_current', true)->value('id');
        $units = fn () => AcademicUnit::active()->where('school_year_id', $syId);

        // A teacher who heads a unit belongs to it.
        $unit = $units()->where('head_user_id', $teacher->id)->first();
        if (! $unit) {
            $head = $this->workflow->academicUnitHeadFor($full);
            $unit = $head ? $units()->where('head_user_id', $head->id)->first() : null;
        }

        return $this->memo[$teacher->id] = $unit;
    }

    public function isInUnitOf(User $head, User $teacher): bool
    {
        $unit = $this->unitFor($teacher);

        return $unit !== null && (int) $unit->head_user_id === (int) $head->id;
    }

    /**
     * Who must hear about these teachers' released results: headUserId => [teacherIds]. A teacher with no unit, or
     * whose head account is inactive, goes to every active CID Chief so nothing is dropped silently.
     *
     * @param  iterable<int>  $teacherIds
     * @return array<int, list<int>>
     */
    public function headsFor(iterable $teacherIds): array
    {
        $map = [];
        $chiefs = null;
        foreach ($teacherIds as $teacherId) {
            $teacher = User::find($teacherId);
            if (! $teacher) {
                continue;
            }
            $headId = $this->unitFor($teacher)?->head_user_id;
            if ($headId && User::where('id', $headId)->where('status', 'active')->exists()) {
                $map[(int) $headId][] = (int) $teacherId;
                continue;
            }
            // Resolved lazily: FollowUpService itself depends on this class.
            $chiefs ??= app(FollowUpService::class)->chiefs()->pluck('id');
            foreach ($chiefs as $chiefId) {
                $map[(int) $chiefId][] = (int) $teacherId;
            }
        }

        return $map;
    }

    /** True when this user heads an active academic unit this school year (a CID Chief fallback recipient does not). */
    public function isUnitHead(User $user): bool
    {
        $syId = SchoolYear::where('is_current', true)->value('id');

        return AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $user->id)->exists();
    }
}
