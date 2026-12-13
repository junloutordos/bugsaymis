<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Controller;
use App\Services\StudentAttendance\StudentGoogleLinkGuard;
use App\Services\StudentAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (session()->has('student_pisaysystemID')) {
            return redirect()->route('student-portal.dashboard');
        }

        return Inertia::render('StudentPortal/Login');
    }

    /**
     * GET /student-portal/auth/google
     * Starts server-side Google OAuth; the shared /auth/google/callback hands
     * the verified identity back to handleGoogleIdentity() via a session flag.
     */
    public function redirectToGoogle()
    {
        session()->put(GoogleAuthController::CONTEXT_KEY, GoogleAuthController::CONTEXT_STUDENT_PORTAL);

        return Socialite::driver('google')
            ->with(['hd' => 'crc.pshs.edu.ph'])
            ->redirect();
    }

    /**
     * Called with a Google-verified, domain-checked identity.
     */
    public function handleGoogleIdentity(string $email, string $name): RedirectResponse
    {
        // Check if already linked to a student record
        $link = DB::table('student_google_links')
            ->where('google_email', $email)
            ->first();

        if ($link) {
            $student = DB::table('students')
                ->where('pisaysystemID', $link->pisaysystemID)
                ->first();

            if ($student) {
                if ($student->status === 'Withdrawn') {
                    $this->audit('auth.login', $student, $email, 'denied', ['reason' => 'withdrawn']);

                    return redirect()->route('student-portal.login')
                        ->with('error', 'This account is no longer active.');
                }

                $this->startSession($student, $email);
                $this->audit('auth.login', $student, $email);

                return redirect()->route('student-portal.dashboard');
            }

            // Stale link — delete and ask to re-link
            DB::table('student_google_links')->where('google_email', $email)->delete();
        }

        // First time — store Google info in session and send to link page
        session()->put('student_portal_google_email', $email);
        session()->put('student_portal_google_name', $name);

        return redirect()->route('student-portal.link');
    }

    public function showLink()
    {
        if (! session()->has('student_portal_google_email')) {
            return redirect()->route('student-portal.login');
        }

        if (session()->has('student_pisaysystemID')) {
            return redirect()->route('student-portal.dashboard');
        }

        return Inertia::render('StudentPortal/Link', [
            'google_name' => session('student_portal_google_name'),
        ]);
    }

    public function submitLink(Request $request)
    {
        $googleEmail = session('student_portal_google_email');

        if (! $googleEmail) {
            return redirect()->route('student-portal.login');
        }

        $validated = $request->validate([
            'pisaysystemID' => ['required', 'string', 'max:20'],
        ]);

        if ($locked = StudentGoogleLinkGuard::lockedOut($googleEmail)) {
            $this->audit('auth.link', null, $googleEmail, 'denied', ['reason' => 'locked_out']);

            return back()->withErrors(['pisaysystemID' => $locked]);
        }

        $pisayID = trim($validated['pisaysystemID']);

        $student = DB::table('students')
            ->where('pisaysystemID', $pisayID)
            ->whereIn('status', ['Enrolled', 'Grade13'])
            ->first();

        if (! $student) {
            StudentGoogleLinkGuard::recordFailure($googleEmail);
            $this->audit('auth.link', null, $googleEmail, 'failed', ['reason' => 'no_active_student', 'pisaysystemID' => $pisayID]);

            return back()->withErrors([
                'pisaysystemID' => 'No active student record found for that ID. Make sure you are currently enrolled and the ID is correct.',
            ]);
        }

        $mismatch = StudentGoogleLinkGuard::checkMismatch($student, $googleEmail);

        if ($mismatch) {
            StudentGoogleLinkGuard::recordFailure($googleEmail);
            $this->audit('auth.link', $student, $googleEmail, 'denied', ['reason' => 'email_mismatch']);

            return back()->withErrors(['pisaysystemID' => $mismatch]);
        }

        $replaced = StudentGoogleLinkGuard::releaseOutdatedLinks($student, $googleEmail);

        // Prevent one pisaysystemID from being linked to multiple Google accounts
        $existingLink = DB::table('student_google_links')
            ->where('pisaysystemID', $pisayID)
            ->where('google_email', '!=', $googleEmail)
            ->exists();

        if ($existingLink) {
            StudentGoogleLinkGuard::recordFailure($googleEmail);
            $this->audit('auth.link', $student, $googleEmail, 'denied', ['reason' => 'already_linked']);

            return back()->withErrors([
                'pisaysystemID' => 'This PISAY ID is already linked to another Google account. Contact the Guidance Office if this is an error.',
            ]);
        }

        DB::table('student_google_links')->updateOrInsert(
            ['google_email' => $googleEmail],
            ['pisaysystemID' => $pisayID, 'linked_at' => now()]
        );

        StudentGoogleLinkGuard::backfillEmailIfBlank($student, $googleEmail);
        StudentGoogleLinkGuard::clearFailures($googleEmail);

        session()->forget(['student_portal_google_email', 'student_portal_google_name']);

        $this->startSession($student, $googleEmail);
        $this->audit('auth.link', $student, $googleEmail, 'success', $replaced ? ['replaced' => $replaced] : []);

        return redirect()->route('student-portal.dashboard');
    }

    public function logout(Request $request)
    {
        // An Administrator viewing as a student has nowhere to "sign out" to except back to their own account.
        $impersonation = app(\App\Services\Impersonation\ImpersonationService::class);
        if ($impersonation->isImpersonatingStudent($request)) {
            $impersonation->leave($request);

            return redirect()->route('impersonate.index')->with('success', 'You stopped viewing as the student.');
        }

        if ($request->session()->has('student_pisaysystemID')) {
            StudentAuditLogger::log(['category' => 'auth', 'action' => 'auth.logout'], $request);
        }

        try {
            app(\App\Services\Atlas\LiveAccess\PresenceRecorder::class)->forget($request);
        } catch (\Throwable) {
        }

        $request->session()->forget([
            'student_pisaysystemID',
            'student_grade_level',
            'student_name',
            'student_google_email',
            'student_portal_google_email',
            'student_portal_google_name',
        ]);

        return redirect()->route('student-portal.login')
            ->with('success', 'You have been signed out.');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $details */
    private function audit(string $action, ?object $student, string $email, string $outcome = 'success', array $details = []): void
    {
        StudentAuditLogger::log([
            'category' => 'auth',
            'action' => $action,
            'outcome' => $outcome,
            'actor_type' => $student ? 'student' : 'guest',
            'actor_id' => $student->id ?? null,
            'actor_name' => $student ? StudentAuditLogger::studentName($student) : session('student_portal_google_name'),
            'actor_email' => $email,
            'pisaysystem_id' => $student->pisaysystemID ?? null,
            'new_values' => $details ?: null,
        ]);
    }

    private function startSession(object $student, string $googleEmail): void
    {
        $gradeLevel = \App\Services\StudentPortal\GradeLevel::compute((int) $student->batch);

        session()->put('student_pisaysystemID', $student->pisaysystemID);
        session()->put('student_grade_level', $gradeLevel);
        session()->put('student_name', trim("{$student->lastname}, {$student->firstname}"));
        session()->put('student_google_email', $googleEmail);
        session()->regenerate();
    }
}
