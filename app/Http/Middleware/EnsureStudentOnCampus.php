<?php

namespace App\Http\Middleware;

use App\Services\TeacherEvaluation\CampusAccess;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudentOnCampus
{
    public const MESSAGE = 'Teacher evaluation can only be completed while connected to the campus network.';

    public function __construct(
        private CampusAccess $campus,
        private StudentEvaluationService $evaluations,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->campus->allows($request, $this->evaluations->openPeriod())) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return redirect()->route('student-portal.teacher-evaluations.index')->with('error', self::MESSAGE);
    }
}
