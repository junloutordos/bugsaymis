<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeroomAttendance\Concerns\ResolvesGridContext;
use App\Services\HomeroomAttendance\QuarterService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\HomeroomAttendance\SubjectComplianceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Did each subject teacher log Class Record attendance on the days their class
 * met? Per-section matrix for advisers and coordinators; an all-sections
 * overview + teacher ranking and reminders for coordinators/admin.
 */
class ComplianceController extends Controller
{
    use ResolvesGridContext;

    public function __construct(
        private RosterService $roster,
        private SubjectComplianceService $compliance,
        private QuarterService $quarters,
    ) {
    }

    // ── GET /homeroom-attendance/compliance ────────────────────────────────────

    public function index()
    {
        [, $sy] = $this->shellContext();

        return Inertia::render('HomeroomAttendance/Compliance/Index', [
            'schoolYear' => $sy->only(['id', 'name']),
        ]);
    }

    // ── GET /homeroom-attendance/compliance/overview ───────────────────────────

    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate(['quarter' => ['nullable', 'in:0,1,2,3,4']]);
        [$user, $sy] = $this->shellContext();
        $term = $this->roster->currentAcademicTerm($sy);

        $ranges = $this->quarters->ranges($sy->id);
        $quarter = $this->quarters->requested($data['quarter'] ?? null, $ranges, $ranges->pluck('quarter')->all());

        return response()->json([
            'quarter'     => $quarter,
            'tabs'        => $this->quarters->tabs($ranges, $ranges->pluck('quarter')->all()),
            'hasCalendar' => $ranges->isNotEmpty(),
        ] + $this->compliance->overview($user, $sy, $term, $quarter));
    }

    // ── GET /homeroom-attendance/compliance/matrix ─────────────────────────────

    public function matrix(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['required', 'integer'],
            'quarter' => ['required', 'in:0,1,2,3,4'],
        ]);
        [, $sy, $section] = $this->sectionContext((int) $data['section']);

        return response()->json($this->compliance->matrix($section, $sy, (int) $data['quarter']));
    }

    // ── POST /homeroom-attendance/compliance/remind ────────────────────────────

    public function remind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'teacher_id' => ['required', 'integer', 'exists:users,id'],
            'section_id' => ['nullable', 'integer'],
            'quarter'    => ['required', 'in:0,1,2,3,4'],
        ]);

        [$user, $sy] = $this->shellContext();
        $term = $this->roster->currentAcademicTerm($sy);
        $section = isset($data['section_id']) ? $this->sectionContext((int) $data['section_id'])[2] : null;

        $result = $this->compliance->remind($user, $sy, $term, (int) $data['teacher_id'], $section, (int) $data['quarter']);

        return response()->json($result + ['message' => 'Reminder sent.']);
    }
}
