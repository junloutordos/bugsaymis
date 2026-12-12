<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpAnecdotalReport;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\FacultyLoading\SchoolYear;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The Reports menu on the ALP page (SWR-2026-0070): one report type across the clubs the viewer may see. */
class AlpReportRegisterController extends Controller
{
    public const TYPES = [
        'accomplishment' => 'Accomplishment Reports',
        'attendance_summary' => 'Attendance Summaries',
        'attendance_infractions' => 'Attendance Infractions',
        'anecdotal' => 'Anecdotal Reports',
        'activity_proposal' => 'Activity Proposals',
        'activity_report' => 'Activity Reports',
    ];

    /** Consolidated reports, keyed as AlpConsolidatedReportController expects. */
    public const CONSOLIDATED = [
        'terminal' => 'Terminal Report',
        'accreditation' => 'Accreditation Documents',
        'attendance' => 'Attendance Infractions',
        'certificates' => 'Certificates of Completion',
        'financials' => 'Financials',
        'quarterly' => 'Quarterly Accomplishment Reports',
        'summary' => 'Summary Reports',
        'recognized' => 'List of Recognized ALP Programs',
        'awards' => 'Awards',
    ];

    /** One page that lists every ALP report, instead of a long dropdown. */
    public function hub(Request $request)
    {
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);

        return Inertia::render('CID/ALP/ReportsHub', [
            'registers' => collect(self::TYPES)->map(fn ($name, $type) => ['type' => $type, 'name' => $name])->values(),
            'consolidated' => collect(self::CONSOLIDATED)->map(fn ($name, $key) => ['key' => $key, 'name' => $name])->values(),
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id,
        ]);
    }

    public function __invoke(Request $request, string $type)
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        $user = $request->user();
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $schoolYearId = $request->integer('school_year_id') ?: $schoolYears->firstWhere('is_current', true)?->id;

        // Anecdotal reports are about one scholar, so fewer people see them than the club's other reports.
        $elevated = $user->isSuperAdmin() || $user->hasAnyPermission($type === 'anecdotal'
            ? ['alp.manage', 'alp.coordinate']
            : ['alp.manage', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit']);
        $cycleIds = AlpProgramCycle::where('school_year_id', $schoolYearId)
            ->when(! $elevated, fn ($q) => $q->where(fn ($s) => $s->where('adviser_id', $user->id)->orWhere('coordinator_id', $user->id)))
            ->pluck('id');

        $rows = $type === 'anecdotal'
            ? AlpAnecdotalReport::with(['cycle.program:id,name', 'membership.student'])->whereIn('alp_program_cycle_id', $cycleIds)->latest('id')->get()
                ->map(fn ($r) => [
                    'id' => $r->id, 'cycle_id' => $r->alp_program_cycle_id, 'club' => $r->cycle?->program?->name,
                    'subject' => $r->membership?->student?->full_name, 'period' => $r->quarter, 'status' => $r->status,
                    'pdf_url' => route('alp.anecdotals.pdf', $r->id),
                ])
            : AlpReport::with(['cycle.program:id,name', 'activity:id,title'])->whereIn('alp_program_cycle_id', $cycleIds)->where('report_type', $type)->latest('id')->get()
                ->map(fn ($r) => [
                    'id' => $r->id, 'cycle_id' => $r->alp_program_cycle_id, 'club' => $r->cycle?->program?->name,
                    'subject' => $r->isActivityForm() ? \App\Services\ALP\AlpReportSigningService::subject($r) : null,
                    'period' => $r->isActivityForm() ? $r->form_no : $r->period, 'status' => $r->status,
                    'pdf_url' => $r->isActivityForm() ? route('alp.activity-forms.pdf', $r->id) : route('alp.reports.pdf', [$r->alp_program_cycle_id, $r->id]),
                ]);

        return Inertia::render('CID/ALP/Reports', [
            'type' => $type,
            'title' => self::TYPES[$type],
            'rows' => $rows->sortBy('club')->values(),
            'schoolYears' => $schoolYears,
            'selectedSchoolYearId' => $schoolYearId,
        ]);
    }
}
