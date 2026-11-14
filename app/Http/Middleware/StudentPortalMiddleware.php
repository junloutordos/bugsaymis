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

        // A session is only as good as the link that created it: if the Google account no longer maps to this
        // PISAY ID (link corrected or removed), end the session instead of keeping the old identity.
        $googleEmail = $request->session()->get('student_google_email');
        // An Administrator viewing as the student has no Google link to recheck (see ImpersonationService::startStudent).
        if ($googleEmail && ! $request->session()->has('student_impersonated_by') && ! DB::table('student_google_links')
            ->where('google_email', $googleEmail)->where('pisaysystemID', $pisaysystemID)->exists()) {
            $request->session()->forget(['student_pisaysystemID', 'student_grade_level', 'student_name', 'student_google_email']);

            return redirect()->route('student-portal.login')
                ->with('error', 'Please sign in again.');
        }

        return $next($request);
    }
}
