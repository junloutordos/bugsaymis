<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class StudentPortalMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $pisaysystemID = $request->session()->get('student_pisaysystemID');

        if (! $pisaysystemID) {
            return redirect()->route('student-portal.login')
                ->with('error', 'Please sign in to access the student portal.');
        }

        $status = DB::table('students')->where('pisaysystemID', $pisaysystemID)->value('status');

        if ($status === 'Withdrawn') {
            $request->session()->forget(['student_pisaysystemID', 'student_grade_level', 'student_name', 'student_google_email']);

            return redirect()->route('student-portal.login')
                ->with('error', 'This account is no longer active.');
        }

        return $next($request);
    }
}
