<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeroomAttendance\Concerns\ResolvesGridContext;
use App\Models\HomeroomAttendance\FlagAttendanceDate;
use App\Models\User;
use App\Services\HomeroomAttendance\FlagAttendancePdfService;
use App\Services\HomeroomAttendance\FlagGridService;
use App\Services\HomeroomAttendance\QuarterAttendancePdfService;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\HomeroomAttendance\RosterService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FlagAttendanceController extends Controller
{
    use ResolvesGridContext;

    private const EVENTS = ['flag_ceremony' => 'Flag Ceremony', 'flag_retreat' => 'Flag Retreat'];

    public function __construct(
        private RosterService $roster,
        private FlagGridService $grid,
        private FlagAttendancePdfService $pdf,
        private QuarterAttendancePdfService $quarterPdf,
        private QuarterService $quarters,
    ) {
    }

    // ── GET /homeroom-attendance/flag ──────────────────────────────────────────

    public function index(Request $request)
    {
        [, $sy, $sections] = $this->shellContext();

        $eventType = $request->query('event_type', 'flag_ceremony');
        abort_unless(array_key_exists($eventType, self::EVENTS), 422, 'Invalid event type.');

        return Inertia::render('HomeroomAttendance/Flag/Index', [
            'sections'   => $this->shellSections($sections),
            'sectionId'  => $this->sectionFromQuery($request, $sections),
            'eventType'  => $eventType,
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    // ── GET /homeroom-attendance/flag/grid ─────────────────────────────────────

    public function gridData(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section'    => ['required', 'integer'],
            'event_type' => ['required', 'in:flag_ceremony,flag_retreat'],
            'quarter'    => ['nullable', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->grid->build($section, $sy, $data['event_type'], $data['quarter'] ?? null));
    }

    // ── POST /homeroom-attendance/flag/dates ───────────────────────────────────

    public function addDate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer'],
            'event_type' => ['required', 'in:flag_ceremony,flag_retreat'],
            'date'       => ['required', 'date_format:Y-m-d'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section_id']);

        $date = $this->grid->addDate($section, $sy, $data['event_type'], $data['date'], $user->id);

        return response()->json([
            'id' => $date->id,
            'date' => $date->date->toDateString(),
            'quarter' => $this->quarters->bucket($this->quarters->ranges($sy->id), $date->date->toDateString()),
        ]);
    }

    // ── DELETE /homeroom-attendance/flag/dates/{date} ──────────────────────────

    public function deleteDate(FlagAttendanceDate $date): JsonResponse
    {
        $this->sectionContext($date->section_id);
        $date->delete();

        return response()->json(['message' => 'Date removed.']);
    }

    // ── POST /homeroom-attendance/flag/records ─────────────────────────────────

    public function saveRecords(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section_id'                 => ['required', 'integer'],
            'event_type'                 => ['required', 'in:flag_ceremony,flag_retreat'],
            'records'                    => ['required', 'array', 'min:1', 'max:5000'],
            'records.*.date'             => ['required', 'date_format:Y-m-d'],
            'records.*.student_id'       => ['required', 'integer'],
            'records.*.status'           => ['required', 'in:present,absent,tardy'],
            'records.*.remarks'          => ['nullable', 'string', 'max:255'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section_id']);

        $this->grid->saveCells($section, $sy, $data['event_type'], $user->id, $data['records']);

        return response()->json(['message' => 'Attendance saved.']);
    }

    // ── GET /homeroom-attendance/flag/print ────────────────────────────────────

    public function printQuarter(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'section'    => ['required', 'integer'],
            'event_type' => ['required', 'in:flag_ceremony,flag_retreat'],
            'quarter'    => ['required', 'in:0,1,2,3,4'],
        ]);
        [$user, $sy, $section] = $this->sectionContext((int) $data['section']);

        $grid = $this->grid->build($section, $sy, $data['event_type'], $data['quarter']);

        $headers = array_map(fn ($c) => [
            'label' => Carbon::parse($c['date'])->format('j'),
            'sub'   => Carbon::parse($c['date'])->format('M'),
        ], $grid['columns']);

        $rows = array_map(fn ($student) => [
            'name'   => $student['name'],
            'sex'    => $student['sex'],
            'cells'  => array_map(
                fn ($c) => ['present' => 'P', 'absent' => 'A', 'tardy' => 'T'][$student['cells'][$c['date']]['status']],
                $grid['columns'],
            ),
            'totals' => [$student['totals']['present'], $student['totals']['absent'], $student['totals']['tardy']],
        ], $grid['students']);

        $label = self::EVENTS[$data['event_type']];

        return $this->quarterPdf->render(
            $label.' Attendance',
            $section, $sy, $grid['quarter'], $headers, $rows,
            ['Present', 'Absent', 'Tardy'],
            $this->advisoryUserFor($user, $sy, $section),
            str_replace(' ', '-', $label).'-Attendance',
            'P = Present, A = Absent, T = Tardy.',
        );
    }

    // ── GET /homeroom-attendance/flag/{date}/print ──────────────────────────────

    public function print(int $date): StreamedResponse
    {
        $attendanceDate = FlagAttendanceDate::with('section')->findOrFail($date);

        $user = Auth::user();
        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        abort_unless(
            $this->roster->canAccessSection($user, $attendanceDate->section_id, $term->id),
            403,
            'You do not have access to that section.',
        );

        $adviser = User::find($attendanceDate->taken_by);

        return $this->pdf->render($attendanceDate, $attendanceDate->section, $adviser);
    }
}
