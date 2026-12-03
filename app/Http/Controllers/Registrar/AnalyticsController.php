<?php

namespace App\Http\Controllers\Registrar;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\Registrar\StudentAcademicStanding;
use App\Models\Registrar\StudentAnnualGrade;
use App\Models\Registrar\StudentEnrollment;
use App\Services\Registrar\GeographicAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AnalyticsController extends Controller
{
    public function index(Request $request, GeographicAnalyticsService $geoService): Response
    {
        $this->authorize('students.analytics.view');

        $currentId    = SchoolYear::where('is_current', true)->value('id');
        $schoolYearId = (int) $request->input('school_year_id', $currentId);
        $schoolYears  = SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']);

        // ── Enrollment stats (all 6 statuses, per grade) ────────────────────────
        $enrollmentByGrade = StudentEnrollment::where('school_year_id', $schoolYearId)
            ->selectRaw('grade_level, status, COUNT(*) as count')
            ->groupBy('grade_level', 'status')
            ->get()
            ->groupBy('grade_level')
            ->map(fn ($rows) => $rows->keyBy('status')->map->count);

        $enrollmentSummary = collect(range(7, 12))->map(fn ($g) => [
            'grade'       => $g,
            'label'       => "Grade {$g}",
            'enrolled'    => $enrollmentByGrade->get($g, collect())->get('enrolled', 0),
            'dropped'     => $enrollmentByGrade->get($g, collect())->get('dropped', 0),
            'transferred' => $enrollmentByGrade->get($g, collect())->get('transferred_out', 0),
            'on_leave'    => $enrollmentByGrade->get($g, collect())->get('on_leave', 0),
            'completed'   => $enrollmentByGrade->get($g, collect())->get('completed', 0),
            'withdrawn'   => $enrollmentByGrade->get($g, collect())->get('withdrawn', 0),
            'total'       => $enrollmentByGrade->get($g, collect())->sum(),
        ])->values();

        $totals = [
            'enrolled'    => $enrollmentSummary->sum('enrolled'),
            'dropped'     => $enrollmentSummary->sum('dropped'),
            'transferred' => $enrollmentSummary->sum('transferred'),
            'on_leave'    => $enrollmentSummary->sum('on_leave'),
            'completed'   => $enrollmentSummary->sum('completed'),
            'withdrawn'   => $enrollmentSummary->sum('withdrawn'),
        ];
        $totals['total'] = array_sum($totals);

        // ── Section utilisation (regular homeroom sections only) ────────────────
        // Elective (`ELEC-...`) and science-core lab (`SCI-...`) sections share
        // the same `sections` table but aren't homeroom sections with a fixed
        // roster/capacity in the same sense — excluded from this card.
        $sections = Section::where('school_year_id', $schoolYearId)
            ->where('is_active', true)
            ->where('sectionname', 'not like', 'ELEC-%')
            ->where('sectionname', 'not like', 'SCI-%')
            ->get(['id', 'sectionname', 'levelid', 'capacity']);

        $enrolledPerSection = StudentEnrollment::where('school_year_id', $schoolYearId)
            ->where('status', 'enrolled')
            ->selectRaw('section_id, COUNT(*) as count')
            ->groupBy('section_id')
            ->pluck('count', 'section_id');

        // Standard homeroom section size for this chart's % of capacity — PSHS
        // sections are sized at 30 scholars regardless of what each section's own
        // `capacity` column stores (dev data has stray 35/45 values); that column
        // is left untouched since other features (rosters, etc.) still read it.
        $standardSectionSize = 30;

        $sectionStats = $sections->map(fn ($s) => [
            'id'        => $s->id,
            'name'      => $s->sectionname,
            'grade'     => $s->levelid,
            'capacity'  => $s->capacity,
            'enrolled'  => $enrolledPerSection->get($s->id, 0),
            'pct'       => round($enrolledPerSection->get($s->id, 0) / $standardSectionSize * 100),
        ])->sortBy(['grade', 'name'])->values();

        // ── Academic standing distribution ─────────────────────────────────────
        $standingDist = StudentAcademicStanding::where('school_year_id', $schoolYearId)
            ->selectRaw('standing, COUNT(*) as count')
            ->groupBy('standing')
            ->pluck('count', 'standing');

        // ── Honors distribution ────────────────────────────────────────────────
        $honorsDist = StudentAcademicStanding::where('school_year_id', $schoolYearId)
            ->where('honors', '<>', 'None')
            ->selectRaw('honors, COUNT(*) as count')
            ->groupBy('honors')
            ->pluck('count', 'honors');

        // ── At-risk students (failing subjects) ───────────────────────────────
        $atRisk = StudentAnnualGrade::where('school_year_id', $schoolYearId)
            ->where('final_ge', '>', 3.0)
            ->selectRaw('student_id, COUNT(*) as failed_count')
            ->groupBy('student_id')
            ->orderByDesc('failed_count')
            ->limit(20)
            ->get();

        // ── GWA distribution (by range) ────────────────────────────────────────
        $gwaBuckets = StudentAcademicStanding::where('school_year_id', $schoolYearId)
            ->whereNotNull('gwa')
            ->get('gwa')
            ->groupBy(function ($s) {
                $g = (float) $s->gwa;
                if ($g <= 1.25) return '1.00–1.25';
                if ($g <= 1.50) return '1.26–1.50';
                if ($g <= 1.75) return '1.51–1.75';
                if ($g <= 2.00) return '1.76–2.00';
                if ($g <= 2.50) return '2.01–2.50';
                if ($g <= 3.00) return '2.51–3.00';
                return '> 3.00 (Failed)';
            })
            ->map->count()
            ->toArray();

        // ── Demographics: sex distribution ──────────────────────────────────────
        $sexDist = DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->where('se.school_year_id', $schoolYearId)
            ->where('se.status', 'enrolled')
            ->whereNotNull('se.section_id')
            ->selectRaw("COALESCE(NULLIF(TRIM(s.sex), ''), 'Unspecified') as sex, COUNT(*) as count")
            ->groupBy('sex')
            ->pluck('count', 'sex');

        // ── Demographics: average age per grade level ───────────────────────────
        // Guards against placeholder dates (e.g. '0000-00-00' from legacy
        // imports) that Carbon parses into a nonsense multi-century age and
        // silently wreck the average for that grade — excluded via a sane
        // bounds check rather than a special case for the one literal value.
        $ageByGrade = DB::table('student_enrollments as se')
            ->join('students as s', 's.id', '=', 'se.student_id')
            ->where('se.school_year_id', $schoolYearId)
            ->where('se.status', 'enrolled')
            ->whereNotNull('se.section_id')
            ->whereNotNull('s.birthday')
            ->where('s.birthday', '<>', '0000-00-00')
            ->select('se.grade_level', 's.birthday')
            ->get()
            ->map(fn ($r) => (object) [
                'grade_level' => $r->grade_level,
                'age'         => Carbon::parse($r->birthday)->diffInYears(now()),
            ])
            ->filter(fn ($r) => $r->age >= 5 && $r->age <= 30)
            ->groupBy('grade_level')
            ->map(fn ($rows) => round($rows->avg('age'), 1));

        // ── Demographics: enrollment type breakdown ─────────────────────────────
        $enrollmentTypeDist = StudentEnrollment::where('school_year_id', $schoolYearId)
            ->where('status', 'enrolled')
            ->whereNotNull('section_id')
            ->selectRaw('enrollment_type, COUNT(*) as count')
            ->groupBy('enrollment_type')
            ->pluck('count', 'enrollment_type');

        // ── Pending placement (enrolled, no section yet) ────────────────────────
        $pendingPlacementCount = StudentEnrollment::where('school_year_id', $schoolYearId)
            ->where('status', 'enrolled')
            ->whereNull('section_id')
            ->count();

        // ── Geographic origin (national province view) ──────────────────────────
        $geographic = $geoService->provinceCounts($schoolYearId);

        return Inertia::render('Registrar/Analytics/Index', [
            'schoolYears'           => $schoolYears,
            'selectedSchoolYear'    => $schoolYearId,
            'totals'                => $totals,
            'enrollmentByGrade'     => $enrollmentSummary,
            'sectionStats'          => $sectionStats,
            'standingDist'          => $standingDist,
            'honorsDist'            => $honorsDist,
            'atRisk'                => $atRisk,
            'gwaBuckets'            => $gwaBuckets,
            'sexDist'               => $sexDist,
            'ageByGrade'            => $ageByGrade,
            'enrollmentTypeDist'    => $enrollmentTypeDist,
            'statusMix'             => collect($totals)->except('total'),
            'pendingPlacementCount' => $pendingPlacementCount,
            'geographic'            => $geographic,
        ]);
    }

    public function geographicCities(Request $request, string $provinceCode, GeographicAnalyticsService $geoService): JsonResponse
    {
        $this->authorize('students.analytics.view');

        $schoolYearId = (int) $request->input('school_year_id',
            SchoolYear::where('is_current', true)->value('id'));

        return response()->json($geoService->cityCounts($schoolYearId, $provinceCode));
    }

    public function geographicStudents(Request $request, string $provinceCode, string $cityCode, GeographicAnalyticsService $geoService): JsonResponse
    {
        $this->authorize('students.analytics.view');

        $schoolYearId = (int) $request->input('school_year_id',
            SchoolYear::where('is_current', true)->value('id'));

        return response()->json($geoService->studentsInCity($schoolYearId, $provinceCode, $cityCode));
    }

    public function caragaBreakdown(Request $request, GeographicAnalyticsService $geoService): JsonResponse
    {
        $this->authorize('students.analytics.view');

        $schoolYearId = (int) $request->input('school_year_id',
            SchoolYear::where('is_current', true)->value('id'));

        return response()->json($geoService->caragaBreakdown($schoolYearId));
    }

    public function unidentifiableAddresses(Request $request, GeographicAnalyticsService $geoService): JsonResponse
    {
        $this->authorize('students.analytics.view');

        $schoolYearId = (int) $request->input('school_year_id',
            SchoolYear::where('is_current', true)->value('id'));

        return response()->json($geoService->unidentifiableAddresses($schoolYearId));
    }

    /** Printable version of the map's Caraga/Other Provinces overlay — same header/footer letterhead as the WFH accomplishment print. */
    public function printGeographicBreakdown(Request $request, GeographicAnalyticsService $geoService): Response
    {
        $this->authorize('students.analytics.view');

        $schoolYearId = (int) $request->input('school_year_id',
            SchoolYear::where('is_current', true)->value('id'));
        $schoolYear = SchoolYear::find($schoolYearId);

        return Inertia::render('Registrar/Analytics/PrintGeographicBreakdown', [
            'breakdown'      => $geoService->caragaBreakdown($schoolYearId),
            'schoolYearName' => $schoolYear?->name,
            'generatedBy'    => auth()->user()->name,
        ]);
    }
}
