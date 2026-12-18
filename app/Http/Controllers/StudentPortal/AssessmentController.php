<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\ClassRecord\StudentWeeklyAssessmentView;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Student Portal — the student's approved Weekly Assessment schedule (same data as the approval email). */
class AssessmentController extends Controller
{
    public function __construct(private StudentWeeklyAssessmentView $view)
    {
    }

    public function index(Request $request)
    {
        $studentId = Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');
        abort_unless($studentId, 403);

        try {
            $week = $this->view->forStudent((int) $studentId, $request->query('week'));
        } catch (ModelNotFoundException) {
            abort(404);
        }

        return Inertia::render('StudentPortal/Assessments', ['week' => $week]);
    }
}
