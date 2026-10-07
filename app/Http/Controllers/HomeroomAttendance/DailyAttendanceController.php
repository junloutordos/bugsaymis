<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeroomAttendance\Concerns\ResolvesGridContext;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Services\HomeroomAttendance\DailyGridService;
use App\Services\HomeroomAttendance\QuarterAttendancePdfService;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\HomeroomAttendance\RosterService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DailyAttendanceController extends Controller
{
    use ResolvesGridContext;

    public function __construct(
        private RosterService $roster,
        private DailyGridService $grid,
        private QuarterAttendancePdfService $pdf,
        private QuarterService $quarters,
    ) {}

    // ── GET /homeroom-attendance ───────────────────────────────────────────────

    public function index(Request $request)
    {
        [, $sy, $sections] = $this->shellContext();

        return Inertia::render('HomeroomAttendance/Daily', [
            'sections' => $this->shellSections($sections),
            'sectionId' => $this->sectionFromQuery($request, $sections),
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    // ── GET /homeroom-attendance/daily/grid ────────────────────────────────────

    public function gridData(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['nullable', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->grid->build($section, $sy, $data['quarter'] ?? null));
    }

    // ── POST /homeroom-attendance/daily/dates ──────────────────────────────────

    public function addDate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section_id']);

        $date = $this->grid->addDate($section, $sy, $data['date'], $user->id);

        return response()->json([
            'id' => $date->id,
            'date' => $date->date->toDateString(),
            'quarter' => $this->quarters->bucket($this->quarters->ranges($sy->id), $date->date->toDateString()),
        ]);
    }

    // ── DELETE /homeroom-attendance/daily/dates/{date} ─────────────────────────

    public function deleteDate(AttendanceDate $date): JsonResponse
    {
        $this->sectionContext($date->section_id);
        $this->grid->deleteDate($date);

        return response()->json(['message' => 'Date removed.']);
    }

    // ── POST /homeroom-attendance/daily/records ────────────────────────────────

    public function saveRecords(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer'],
            'records' => ['required', 'array', 'min:1', 'max:5000'],
            'records.*.date' => ['required', 'date_format:Y-m-d'],
            'records.*.student_id' => ['required', 'integer'],
            'records.*.status' => ['required', 'in:present,absent,tardy'],
            'records.*.incomplete_uniform' => ['sometimes', 'boolean'],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section_id']);

        $this->grid->saveCells($section, $sy, $user->id, $data['records']);

        return response()->json(['message' => 'Attendance saved.']);
    }

    // ── GET /homeroom-attendance/daily/print ───────────────────────────────────

    public function print(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['required', 'in:0,1,2,3,4'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section']);

        $grid = $this->grid->build($section, $sy, $data['quarter']);
        $columns = array_values(array_filter($grid['columns'], fn ($c) => $c['saved']));

        $columnHeaders = array_map(fn ($c) => [
            'label' => Carbon::parse($c['date'])->format('j'),
            'sub' => Carbon::parse($c['date'])->format('M'),
        ], $columns);

        $rows = array_map(function ($student) use ($columns) {
            $cells = array_map(function ($c) use ($student) {
                $cell = $student['cells'][$c['date']];
                $code = ['present' => 'P', 'absent' => 'A', 'tardy' => 'T'][$cell['status']];
                if ($cell['status'] === 'absent' && $cell['excused'] === 'excused') {
                    $code .= 'E';
                } elseif ($cell['status'] !== 'present' && $cell['excused'] === 'unexcused') {
                    $code .= 'U';
                }

                return $code.($cell['iu'] ? '*' : '');
            }, $columns);
            $t = $student['totals'];

            return [
                'name' => $student['name'],
                'sex' => $student['sex'],
                'cells' => $cells,
                'totals' => [$t['tardy_count'], $t['excused_absences'], $t['unexcused_absences'], $t['cutting_count'], $t['inc_uniform_count'], rtrim(rtrim(number_format($t['days_present'], 2), '0'), '.')],
            ];
        }, $grid['students']);

        return $this->pdf->render(
            'Daily Attendance — Homeroom',
            $section, $sy, $grid['quarter'], $columnHeaders, $rows,
            ['Tardy', 'Abs (Exc)', 'Abs (Unexc)', 'Cut', 'IU', 'Days Present'],
            $this->advisoryUserFor($user, $sy, $section),
            'Daily-Attendance',
            'P = Present, A = Absent, T = Tardy; E = excused, U = unexcused (set by the Registrar\'s Class Admission Slip); * = Incomplete Uniform. Days Present = school days − (tardy, cutting and unexcused-absence deductions).',
        );
    }
}
