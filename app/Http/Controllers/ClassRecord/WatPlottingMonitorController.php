<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ClassRecord\WatPlottingMonitorExport;
use App\Services\ClassRecord\WatPlottingMonitorService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Plotting Monitoring for the Homeroom Coordinator (own sections) and the Assistant CID Chief for Academic
 * Affairs / administrators (every section): when each teacher plotted against the Wednesday 12 NN deadline.
 */
class WatPlottingMonitorController extends Controller
{
    public function __construct(
        private readonly WatPlottingMonitorService $monitor,
        private readonly WatPlottingMonitorExport $export,
        private readonly AdvisoryScheduleScopeService $advisoryScope,
    ) {}

    public function index(Request $request)
    {
        [$sy, $scope] = $this->context($request);
        $period = $this->monitor->resolvePeriod($sy, $request->query());
        $filters = $this->filters($request, $scope);
        $report = $this->monitor->report($sy, $period, $scope['section_ids'], $filters);

        return Inertia::render('ClassRecord/Wat/Monitoring', [
            'schoolYear' => $sy->name,
            'period' => $period,
            'filters' => $filters + ['section_id' => $filters['section_id'] ?? null, 'grade' => $filters['grade'] ?? null],
            'sections' => $scope['sections'],
            'viewerRole' => $scope['all'] ? 'acidaa' : 'coordinator',
            'rules' => [
                'advance_days' => WatPlottingMonitorService::ADVANCE_DAYS,
                'min_plots' => WatPlottingMonitorService::MIN_PLOTS,
                'usually_late_above' => WatPlottingMonitorService::USUALLY_LATE_ABOVE,
            ],
            'report' => collect($report)->except('plots')->all(),
            'exportQuery' => array_filter($request->query(), fn ($v) => $v !== null && $v !== ''),
        ]);
    }

    /** One teacher's plot-by-plot timeline, loaded when a row is opened. */
    public function teacher(Request $request, int $teacher): JsonResponse
    {
        [$sy, $scope] = $this->context($request);
        $period = $this->monitor->resolvePeriod($sy, $request->query());
        $report = $this->monitor->report($sy, $period, $scope['section_ids'], $this->filters($request, $scope));

        return response()->json(['plots' => $this->monitor->teacherPlots($report['plots'], $teacher)]);
    }

    public function pdf(Request $request)
    {
        [$sy, $scope] = $this->context($request);
        $period = $this->monitor->resolvePeriod($sy, $request->query());
        $report = $this->monitor->report($sy, $period, $scope['section_ids'], $this->filters($request, $scope));

        return $this->export->pdf($sy, $report, $scope['all'] ? 'All sections' : 'My sections');
    }

    public function xlsx(Request $request)
    {
        [$sy, $scope] = $this->context($request);
        $period = $this->monitor->resolvePeriod($sy, $request->query());
        $report = $this->monitor->report($sy, $period, $scope['section_ids'], $this->filters($request, $scope));

        return $this->export->xlsx($sy, $report);
    }

    // ── Access ────────────────────────────────────────────────────────────────

    /** @return array{0:SchoolYear,1:array{all:bool,section_ids:?array,sections:array}} */
    private function context(Request $request): array
    {
        $user = Auth::user();
        $sy = SchoolYear::where('is_current', true)->firstOrFail();

        $all = $user->hasPermission('class-records.admin') || $this->isAcidaa($user, $sy->id);
        $homerooms = null;
        if (! $all) {
            $term = AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first();
            $homerooms = $term ? $this->advisoryScope->sectionIds($user, $term->id, 'wat') : [];
            abort_if($homerooms === [], 403, 'Plotting Monitoring is available to Homeroom Coordinators and the Assistant CID Chief for Academic Affairs.');
        }

        $sections = Section::where('sectionname', 'not like', 'SCI-%')->where('sectionname', 'not like', 'ELEC-%')
            ->where(fn ($q) => $q->where('syid', $sy->id)->orWhere('school_year_id', $sy->id))
            ->when($homerooms !== null, fn ($q) => $q->whereIn('id', $homerooms))
            ->orderBy('levelid')->orderBy('sectionname')->get(['id', 'sectionname', 'levelid'])
            ->map(fn ($s) => ['id' => $s->id, 'label' => "Grade {$s->levelid} {$s->sectionname}", 'level' => (int) $s->levelid])->values()->all();

        return [$sy, [
            'all' => $all,
            'section_ids' => $this->monitor->scopeSectionIds($homerooms, $sy->id),
            'sections' => $sections,
        ]];
    }

    private function isAcidaa(User $user, int $schoolYearId): bool
    {
        $designationIds = Designation::whereIn('code', IPCRWorkflowService::ACIDAA_DESIGNATION_CODES)
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('school_year_id', $schoolYearId)->where('user_id', $user->id)->exists();
    }

    /** Filters, kept inside what the viewer may see. */
    private function filters(Request $request, array $scope): array
    {
        $filters = [];
        if ($request->filled('section_id')) {
            $sectionId = (int) $request->query('section_id');
            abort_unless(collect($scope['sections'])->pluck('id')->contains($sectionId), 403, 'You do not have access to that section.');
            $filters['section_id'] = $sectionId;
        }
        if ($request->filled('grade')) {
            $filters['grade'] = (int) $request->query('grade');
        }
        if ($request->filled('teacher_id')) {
            $filters['teacher_id'] = (int) $request->query('teacher_id');
        }

        return $filters;
    }
}
