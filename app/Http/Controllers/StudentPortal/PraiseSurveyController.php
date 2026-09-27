<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\Student;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class PraiseSurveyController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    private function currentStudent(): Student
    {
        return Student::where('pisaysystemID', session('student_pisaysystemID'))->firstOrFail();
    }

    public function index()
    {
        $student = $this->currentStudent();

        $surveys = PraiseSurveyRoster::where('respondent_type', 'student')
            ->where('student_id', $student->id)
            ->with('criterion.awardType')
            ->get()
            ->reject(fn ($roster) => $roster->hasResponded())
            ->values();

        return Inertia::render('StudentPortal/PraiseSurveys/Index', ['surveys' => $surveys]);
    }

    private function findOwnPendingRoster(int $rosterId): PraiseSurveyRoster
    {
        $student = $this->currentStudent();

        $roster = PraiseSurveyRoster::where('id', $rosterId)
            ->where('respondent_type', 'student')
            ->where('student_id', $student->id)
            ->with('criterion.awardType')
            ->first();

        abort_if(! $roster || $roster->hasResponded(), Response::HTTP_NOT_FOUND);

        return $roster;
    }

    public function show(int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($praiseSurveyRoster);

        $questions = PraiseSurveyQuestion::where('criterion_id', $roster->criterion_id)
            ->where('audience', $roster->questionsAudience())
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('StudentPortal/PraiseSurveys/Show', ['roster' => $roster, 'questions' => $questions]);
    }

    public function submit(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($praiseSurveyRoster);

        $data = $request->validate([
            'item_scores' => 'required|array|min:1',
            'item_scores.*' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $this->workflow->recordSurveyResponse($roster, $data['item_scores'], $data['remarks'] ?? null);

        return redirect()->route('student-portal.praise-surveys.index')->with('success', 'Thank you for completing this survey.');
    }
}
