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

        return Inertia::render('StudentPortal/Dashboard', $overview + [
            'teacher_evaluation' => $card,
            'admission_slips_pending' => $studentId
                ? app(\App\Services\HomeroomAttendance\AdmissionSlipService::class)
                    ->pendingForStudent((int) $studentId)->whereNull('request_status')->count()
                : 0,
        ]);
    }
}
