<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    /** Session flag set by the Student Portal so the shared callback hands off to it. */
    public const CONTEXT_KEY = 'google_oauth_context';
    public const CONTEXT_STUDENT_PORTAL = 'student-portal';

    /**
     * Redirect to Google OAuth (server-side, no popup).
     */
    public function redirect()
    {
        session()->forget(self::CONTEXT_KEY);

        return Socialite::driver('google')
            ->with(['hd' => 'crc.pshs.edu.ph'])
            ->redirect();
    }

    /**
     * Handle Google OAuth callback.
     */
    public function callback()
    {
        $ip = request()->ip();

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            $this->securityLog('warning', 'Socialite Google callback failed', ['ip' => $ip, 'error' => $e->getMessage()]);
            return redirect()->route('login')
                ->with('error', 'Google sign-in failed. Please try again.');
        }

        $email = strtolower(trim($googleUser->getEmail() ?? ''));
        $isStudentPortal = session()->pull(self::CONTEXT_KEY) === self::CONTEXT_STUDENT_PORTAL;
        $failRoute = $isStudentPortal ? 'student-portal.login' : 'login';

        // Enforce PSHS-CRC domain, and that Google has verified the address
        if (! str_ends_with($email, '@crc.pshs.edu.ph') || empty($googleUser->user['email_verified'])) {
            $this->securityLog('warning', 'Socialite login rejected: non-PSHS domain or unverified email', ['email' => $email, 'ip' => $ip]);
            return redirect()->route($failRoute)
                ->with('error', 'Only official PSHS-CRC accounts (@crc.pshs.edu.ph) are allowed.');
        }

        if ($isStudentPortal) {
            return app(\App\Http\Controllers\StudentPortal\AuthController::class)
                ->handleGoogleIdentity($email, (string) $googleUser->getName());
        }

        // User must already exist — admin pre-creates accounts. Never auto-create:
        // students also hold @crc.pshs.edu.ph addresses and must not gain a users row.
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->securityLog('warning', 'Socialite login rejected: account not found', ['email' => $email, 'ip' => $ip]);
            return redirect()->route('login')
                ->with('error', 'Account not found. Contact MIS administrator.');
        }

        // Defense-in-depth: students/parents must only reach /student-portal
        // and AtlasGo — never the main Atlas web app, even if a legacy
        // users row still exists for them (pre-cleanup transition window).
        if (in_array($user->account_type, ['student', 'parent'], true)) {
            $this->securityLog('warning', 'Socialite login rejected: student/parent account_type', ['email' => $email, 'ip' => $ip]);
            return redirect()->route('login')
                ->with('error', 'Student and parent accounts must use the Student Portal or the AtlasGo app.');
        }

        // Block inactive accounts
        if (isset($user->status) && $user->status !== 'active') {
            $this->securityLog('warning', 'Socialite login rejected: inactive account', ['email' => $email, 'ip' => $ip]);
            return redirect()->route('login')
                ->with('error', 'Unable to log in. Contact MIS administrator.');
        }

        // Block suspended accounts (full lockout; lapses on its own once suspended_until passes)
        if ($user->isSuspended()) {
            $this->securityLog('warning', 'Socialite login rejected: suspended account', ['email' => $email, 'ip' => $ip]);
            return redirect()->route('login')
                ->with('error', $user->suspensionMessage());
        }

        // A fresh sign-in never inherits a half-finished "view as" session (it would skip the second factor).
        session()->forget([
            \App\Services\Impersonation\ImpersonationService::KEY_IMPERSONATOR, \App\Services\Impersonation\ImpersonationService::KEY_STARTED_AT,
            \App\Services\Impersonation\ImpersonationService::KEY_REASON, \App\Services\Impersonation\ImpersonationService::KEY_KIND,
            \App\Services\Impersonation\ImpersonationService::KEY_TARGET, \App\Services\Impersonation\ImpersonationService::KEY_SESSION,
            \App\Services\Impersonation\ImpersonationService::KEY_STUDENT_IMPERSONATOR,
        ]);
        Auth::login($user, true);
        // A fresh sign-in always gets today's approvals reminder again.
        app(\App\Services\ApprovalReminderService::class)->forgetToday($user);
        // A fresh Google sign-in must pass the second factor again (or present a trusted-device cookie).
        session()->forget(['mfa_verified_at', 'mfa_fresh_at', \App\Services\HolidayBreak::SESSION_CONTINUED]);
        $this->securityLog('info', 'Socialite login success', ['email' => $email, 'ip' => $ip, 'role' => $user->role ?? 'staff']);

        $this->flagSignatureSetupPrompt($user);
        $this->flagEmployeeIdSetupPrompt($user);

        $role = $user->role ?? 'staff';

        return redirect()->intended($this->getRedirectPath($role));
    }

    /**
     * Flag the session so the next Inertia page render shows the digital
     * signature setup prompt — only while the user still has no signature
     * image or signing PIN. Consumed (pulled) by HandleInertiaRequests.
     */
    protected function flagSignatureSetupPrompt(User $user): void
    {
        if (empty($user->electronic_signature) || empty($user->signature_pin)) {
            session(['prompt_signature_setup' => true]);
        }
    }

    /**
     * Flag the session so the mandatory hire-year/month prompt shows on the
     * next Inertia page render — only while employee_idno_new is still
     * unset. This prompt cannot be dismissed until answered. Once resolved,
     * chains into the second mandatory prompt (DOB, residential address,
     * emergency contact) so the two never show simultaneously.
     */
    protected function flagEmployeeIdSetupPrompt(User $user): void
    {
        if (empty($user->employee_idno_new)) {
            session(['prompt_employee_id_setup' => true]);

            return;
        }

        $missing = app(\App\Services\HR\EmployeeEssentialInfoService::class)->missingFields($user);
        if (! empty($missing)) {
            session(['prompt_essential_info_setup' => true]);
        }
    }

    /**
     * Write to the security log channel, falling back to the default logger
     * if the security log file cannot be opened (e.g. wrong ownership from a
     * root-run cron job creating the daily file first).
     */
    protected function securityLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::channel('security')->{$level}($message, $context);
        } catch (\Throwable $e) {
            Log::{$level}('[security] ' . $message, $context);
        }
    }

    /**
     * Map role → redirect path.
     */
    protected function getRedirectPath(string $role): string
    {
        return match ($role) {
            'Administrator' => '/admin/dashboard',
            'teacher'       => '/teacher/home',
            'student'       => '/student/home',
            default         => '/dashboard',
        };
    }
}
