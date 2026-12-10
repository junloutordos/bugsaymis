<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Services\StudentPortal\PortalDashboardService;
use App\Services\TeacherEvaluation\CampusAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request, PortalDashboardService $service, \App\Services\TeacherEvaluation\StudentEvaluationService $evaluations, CampusAccess $campus)
    {
        $overview = $service->overview(
            session('student_pisaysystemID'),
            (int) session('student_grade_level'),
        );

        $studentId = \App\Models\Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');

        $card = $studentId ? $evaluations->dashboardCard((int) $studentId) : null;
        if ($card) {
            $card['campus_blocked'] = ! $campus->allows($request, $evaluations->openPeriod());
        }

        $seaap = app(\App\Services\Seaap\StudentSeaapService::class);
        $alpCard = $studentId ? $seaap->card((int) $studentId) : null;
        if ($alpCard) {
            $alpCard['campus_blocked'] = ! $seaap->onAllowedNetwork($request, $seaap->openPeriod());
        }

        return Inertia::render('StudentPortal/Dashboard', $overview + [
            'alp_evaluation' => $alpCard,
            'teacher_evaluation' => $card,
            'alp' => $this->alpSummary($studentId ? (int) $studentId : null),
            'admission_slips_pending' => $studentId
                ? app(\App\Services\HomeroomAttendance\AdmissionSlipService::class)
                    ->pendingForStudent((int) $studentId)->whereNull('request_status')->count()
                : 0,
        ]);
    }

    /** @return array{enlisted: bool, needs_signature: int} */
    private function alpSummary(?int $studentId): array
    {
        if (! $studentId || ! ($student = \App\Models\Student::find($studentId))) {
            return ['enlisted' => false, 'needs_signature' => 0];
        }
        $classList = app(\App\Services\StudentSignature\ClassListSigningService::class);
        $memberships = \App\Models\ALP\AlpMembership::where('student_id', $studentId)->where('status', 'active')->get();

        return [
            'enlisted' => $memberships->isNotEmpty(),
            'needs_signature' => $memberships->filter(fn ($m) => $classList->existing($student, $m) === null)->count(),
        ];
    }
}
