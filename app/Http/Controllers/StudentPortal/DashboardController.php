<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Services\StudentPortal\PortalDashboardService;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(PortalDashboardService $service, \App\Services\TeacherEvaluation\StudentEvaluationService $evaluations)
    {
        $overview = $service->overview(
            session('student_pisaysystemID'),
            (int) session('student_grade_level'),
        );

        $studentId = \App\Models\Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');

        return Inertia::render('StudentPortal/Dashboard', $overview + [
            'teacher_evaluation' => $studentId ? $evaluations->dashboardCard((int) $studentId) : null,
        ]);
    }
}
