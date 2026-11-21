<?php

namespace App\Services\Impersonation;

use App\Models\ImpersonationSession;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\HR\ActingAsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * "View as another user" for the Administrator. The admin's id lives in the
 * session; the target is logged in through the normal web guard so every
 * permission check, shared prop and policy sees the target — exactly what
 * the real user sees.
 */
class ImpersonationService
{
    public const KEY_IMPERSONATOR = 'impersonator_id';
    public const KEY_STARTED_AT = 'impersonation_started_at';
    public const KEY_REASON = 'impersonation_reason';
    public const KEY_KIND = 'impersonation_kind';
    public const KEY_RECENT = 'impersonation_recent';
    public const KEY_TARGET = 'impersonation_target_id';
    public const KEY_SESSION = 'impersonation_session_id';

    private const END_REASONS = ['manual' => 'exited', 'expired' => 'expired', 'orphaned' => 'signed_out', 'signed_out' => 'signed_out', 'target_inactive' => 'account_closed'];
    public const KEY_STUDENT_IMPERSONATOR = 'student_impersonated_by';

    public const KIND_EMPLOYEE = 'employee';
    public const KIND_STUDENT = 'student';

    private const STUDENT_KEYS = ['student_pisaysystemID', 'student_grade_level', 'student_name', 'student_google_email', 'student_impersonated_by'];

    /** Set when a signing step ran during this request; the request's database work is then rolled back. */
    private bool $rehearsing = false;

    public function __construct(private ActingAsService $actingAs) {}

    /** True only while the request runs inside EnforceImpersonation's rollback transaction. */
    private bool $scopeActive = false;

    /** The real `s3` disk, held while the sandbox disk is swapped in. */
    private $originalS3Disk = null;

    /** True while a queue worker runs a job that was queued during an impersonation session. */
    private bool $jobSuppressesMail = false;

    public function suppressMailForJob(bool $on, ?int $sessionId = null): void
    {
        $this->jobSuppressesMail = $on;
        $this->jobSessionId = $on ? $sessionId : null;
    }

    /** No email may go out while viewing as someone — including mail queued earlier by such a session. */
    public function shouldSuppressMail(): bool
    {
        return $this->jobSuppressesMail || $this->isActive(request());
    }

    public function beginRehearsalScope(): void
    {
        $this->scopeActive = true;
    }

    public function endRehearsalScope(): void
    {
        $this->scopeActive = false;

        if ($this->originalS3Disk !== null) {
            Storage::set('s3', $this->originalS3Disk);
            $this->originalS3Disk = null;
        }
    }

    /** Swaps the `s3` disk for one whose writes land under the sandbox prefix (see SandboxS3Adapter). */
    private function installSandbox(): void
    {
        if ($this->originalS3Disk !== null) {
            return;
        }

        // Fails closed: if the sandbox cannot be built, the rehearsal stops rather than risk touching the real bucket
        // (a rehearsal delete or overwrite of a real signature image would be destructive).
        try {
            $real = Storage::disk('s3');
            $config = (array) config('filesystems.disks.s3');
            $base = rtrim((string) ($config['root'] ?? ''), '/');
            $prefix = rtrim((string) config('impersonation.sandbox_prefix'), '/');
            $sandbox = Storage::build(array_merge($config, ['root' => $base === '' ? $prefix : $base.'/'.$prefix]));

            $adapter = new \App\Support\Impersonation\SandboxS3Adapter($real->getAdapter(), $sandbox->getAdapter());
            $this->originalS3Disk = $real;
            Storage::set('s3', new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config));
        } catch (\Throwable $e) {
            \Log::error('Impersonation sandbox storage could not be installed: '.$e->getMessage());

            throw new \RuntimeException('Rehearsal storage is unavailable, so signing was stopped before anything could be touched.', 0, $e);
        }
    }

    /**
     * Called by the signing choke points (DigitalSignatureService::verifyPin, the DigitalSignature `creating`
     * event) once rehearsalApplies() is true. Returns true — and flags the request for rollback — only if the
     * rollback scope is actually active; otherwise it returns false so the caller fails closed instead of
     * letting a real signature through un-rolled-back (e.g. a signing step reached on a GET request).
     */
    public function enterRehearsal(): bool
    {
        if (! $this->rehearsalApplies() || ! $this->scopeActive) {
            return false;
        }

        // Flag first: callers such as SignsDocuments::performSign swallow exceptions, and a sandbox that fails to
        // build must still end in a rollback rather than a committed signature.
        $this->rehearsing = true;
        $this->installSandbox();

        return true;
    }

    public function markRehearsal(): void
    {
        $this->enterRehearsal();
    }

    public function isRehearsing(): bool
    {
        return $this->rehearsing;
    }

    public function resetRehearsal(): void
    {
        $this->rehearsing = false;
        $this->scopeActive = false;
    }

    public function rehearsalApplies(?Request $request = null): bool
    {
        return $this->isImpersonatingEmployee($request) && ! $this->commitRealEnabled($request);
    }

    /** Dev-only escape hatch: sign for real while viewing as someone (the dev database is a prod snapshot). */
    public function commitRealEnabled(?Request $request = null): bool
    {
        // Never in production, whatever the config says.
        return (bool) config('impersonation.allow_real_commit') && ! app()->isProduction()
            && (bool) $this->session($request ?? request(), 'impersonation_commit_real');
    }

    public function start(User $admin, User $target, string $reason, Request $request): void
    {
        abort_unless($admin->isSuperAdmin(), 403, 'Only an Administrator can view as another user.');

        $reason = trim($reason);
        $this->assertCanStart($admin, $target, $reason, $request);

        // A delegated "acting as" window and impersonation never stack.
        $this->actingAs->exit($request, 'impersonation');

        $session = $this->openSession($admin, self::KIND_EMPLOYEE, $target->id, $target->name, $target->roles->pluck('name')->values()->all(), $reason, $request);

        AuditLogger::log([
            'user_id' => $admin->id,
            'impersonator_id' => null,
            'impersonation_session_id' => $session->id,
            'action' => 'impersonation.started',
            'auditable_type' => User::class,
            'auditable_id' => $target->id,
            'new_values' => ['target_id' => $target->id, 'target_name' => $target->name, 'reason' => $reason, 'kind' => self::KIND_EMPLOYEE],
        ]);

        $recent = collect($request->session()->get(self::KEY_RECENT, []))
            ->prepend($target->id)->unique()->take(5)->values()->all();

        Auth::login($target);
        $request->session()->regenerate();
        $request->session()->put([
            self::KEY_IMPERSONATOR => $admin->id,
            self::KEY_STARTED_AT => now()->toIso8601String(),
            self::KEY_REASON => $reason,
            self::KEY_KIND => self::KIND_EMPLOYEE,
            self::KEY_TARGET => $target->id,
            self::KEY_SESSION => $session->id,
            self::KEY_RECENT => $recent,
        ]);
    }

    /**
     * Opens the Student Portal as a student. The admin stays signed in on the web guard; only the portal's
     * own session keys are set, so ending the view is just forgetting them.
     */
    public function startStudent(User $admin, Student $student, string $reason, Request $request): void
    {
        abort_unless($admin->isSuperAdmin(), 403, 'Only an Administrator can view as another user.');

        $reason = trim($reason);
        if ($this->isActive($request)) {
            throw ValidationException::withMessages(['student_id' => 'Exit the current proxy session before starting another.']);
        }
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Give a short reason (5–255 characters).']);
        }
        if ($student->status === 'Withdrawn') {
            throw ValidationException::withMessages(['student_id' => 'This student is withdrawn, so their portal is closed.']);
        }

        $studentName = trim("{$student->lastname}, {$student->firstname}");
        $session = $this->openSession($admin, self::KIND_STUDENT, $student->id, $studentName, ['Student'], $reason, $request);

        AuditLogger::log([
            'user_id' => $admin->id,
            'impersonator_id' => null,
            'impersonation_session_id' => $session->id,
            'action' => 'impersonation.started',
            'auditable_type' => Student::class,
            'auditable_id' => $student->id,
            'new_values' => ['target_id' => $student->id, 'target_name' => trim("{$student->lastname}, {$student->firstname}"), 'reason' => $reason, 'kind' => self::KIND_STUDENT],
        ]);

        $request->session()->put([
            'student_pisaysystemID' => $student->pisaysystemID,
            'student_grade_level' => \App\Services\StudentPortal\GradeLevel::compute((int) $student->batch),
            'student_name' => trim("{$student->lastname}, {$student->firstname}"),
            'student_google_email' => null,
            'student_impersonated_by' => $admin->id,
            self::KEY_IMPERSONATOR => $admin->id,
            self::KEY_STARTED_AT => now()->toIso8601String(),
            self::KEY_REASON => $reason,
            self::KEY_KIND => self::KIND_STUDENT,
            self::KEY_SESSION => $session->id,
        ]);
        $request->session()->regenerate();
    }

    /** Restores the admin; returns them, or null when nothing was being impersonated. */
    public function leave(Request $request, string $why = 'manual'): ?User
    {
        $adminId = $this->impersonatorId($request);
        if (! $adminId) {
            return null;
        }

        $student = $this->session($request, self::KEY_KIND) === self::KIND_STUDENT;
        $reason = $request->session()->get(self::KEY_REASON);
        $expectedTarget = $this->session($request, self::KEY_TARGET);
        $sessionId = $this->session($request, self::KEY_SESSION);
        $this->closeSession($request, $why);

        if ($student) {
            $targetType = Student::class;
            $targetId = DB::table('students')->where('pisaysystemID', $request->session()->get('student_pisaysystemID'))->value('id');
            $request->session()->forget(self::STUDENT_KEYS);
        } else {
            $targetType = User::class;
            $targetId = Auth::id();
        }

        $request->session()->forget([self::KEY_IMPERSONATOR, self::KEY_STARTED_AT, self::KEY_REASON, self::KEY_KIND, self::KEY_TARGET]);

        // The browser no longer holds the person being viewed (they were logged out, or someone else signed in):
        // end the session but never sign anyone in as the admin without their credentials.
        if (! $student && $expectedTarget && Auth::id() !== (int) $expectedTarget) {
            AuditLogger::log([
                'user_id' => $adminId,
                'impersonator_id' => null,
                'impersonation_session_id' => $sessionId,
                'action' => 'impersonation.ended',
                'auditable_type' => User::class,
                'auditable_id' => (int) $expectedTarget,
                'new_values' => ['target_id' => (int) $expectedTarget, 'reason' => $reason, 'why' => 'orphaned'],
            ]);

            return null;
        }

        $admin = User::find($adminId);
        if (! $admin) {
            Auth::logout();
            $request->session()->invalidate();

            return null;
        }

        if (Auth::id() !== $admin->id) {
            Auth::login($admin);
        }
        $request->session()->regenerate();

        AuditLogger::log([
            'user_id' => $admin->id,
            'impersonator_id' => null,
            'impersonation_session_id' => $sessionId,
            'action' => $why === 'expired' ? 'impersonation.expired' : 'impersonation.ended',
            'auditable_type' => $targetType,
            'auditable_id' => $targetId,
            'new_values' => ['target_id' => $targetId, 'reason' => $reason, 'why' => $why],
        ]);

        return $admin;
    }

    /** Drops every impersonation key; used when the web guard logs out (see AppServiceProvider). */
    public function forgetKeys(): void
    {
        $request = request();
        if ($request->hasSession()) {
            $this->closeSession($request, 'signed_out');
            $request->session()->forget([
                self::KEY_IMPERSONATOR, self::KEY_STARTED_AT, self::KEY_REASON, self::KEY_KIND, self::KEY_TARGET, self::KEY_SESSION,
                'impersonation_commit_real', ...self::STUDENT_KEYS,
            ]);
        }
    }

    public function isImpersonatingStudent(?Request $request = null): bool
    {
        $request ??= request();

        return $this->isActive($request) && $this->session($request, self::KEY_KIND) === self::KIND_STUDENT;
    }

    /** True once the student being viewed has been withdrawn (their portal is closed). */
    public function viewedStudentIsWithdrawn(Request $request): bool
    {
        return DB::table('students')->where('pisaysystemID', $this->session($request, 'student_pisaysystemID'))->value('status') === 'Withdrawn';
    }

    public function isActive(?Request $request = null): bool
    {
        return $this->impersonatorId($request) !== null;
    }

    public function isImpersonatingEmployee(?Request $request = null): bool
    {
        $request ??= request();

        return $this->isActive($request) && $this->session($request, self::KEY_KIND) === self::KIND_EMPLOYEE;
    }

    public function impersonatorId(?Request $request = null): ?int
    {
        $id = $this->session($request ?? request(), self::KEY_IMPERSONATOR);

        return $id ? (int) $id : null;
    }

    private function openSession(User $admin, string $kind, int $targetId, string $targetName, array $roles, string $reason, Request $request): ImpersonationSession
    {
        return ImpersonationSession::create([
            'admin_id' => $admin->id,
            'kind' => $kind,
            'target_id' => $targetId,
            'target_name' => $targetName,
            'target_roles' => $roles,
            'reason' => $reason,
            'started_at' => now(),
            'expires_at' => now()->addMinutes((int) config('impersonation.max_minutes', 60)),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
        ]);
    }

    /** Marks the open session as ended (once) and forgets its id. */
    private function closeSession(Request $request, string $why): void
    {
        $id = $this->session($request, self::KEY_SESSION);
        if (! $id) {
            return;
        }

        ImpersonationSession::whereKey($id)->whereNull('ended_at')
            ->update(['ended_at' => now(), 'end_reason' => self::END_REASONS[$why] ?? 'exited']);
        $request->session()->forget(self::KEY_SESSION);
    }

    /** The session an audit row written now belongs to (employee view only; the admin's own rows are never tagged). */
    public function currentSessionId(): ?int
    {
        return $this->isImpersonatingEmployee(request()) ? $this->rawSessionId() : null;
    }

    /** Student-portal rows while an Administrator views the portal as a student. */
    public function currentStudentSessionId(): ?int
    {
        return $this->isImpersonatingStudent(request()) ? $this->rawSessionId() : null;
    }

    private function rawSessionId(): ?int
    {
        $id = $this->session(request(), self::KEY_SESSION);

        return $id ? (int) $id : null;
    }

    /** Carried in a queued job's payload so mail held back later still lands on the right session. */
    private ?int $jobSessionId = null;

    public function sessionIdForMail(): ?int
    {
        return $this->jobSessionId ?? $this->rawSessionId();
    }

    /** Adds one to a counter of the current session (or of a given one). */
    public function bump(string $column, ?int $sessionId = null): void
    {
        $id = $sessionId ?? $this->rawSessionId();
        if ($id && in_array($column, ['actions_count', 'rehearsals_count', 'blocked_count', 'mail_held_count'], true)) {
            ImpersonationSession::whereKey($id)->increment($column);
        }
    }

    /** Admin id to stamp on employee-side audit rows (null when not impersonating or no session, e.g. jobs/console). */
    public function currentImpersonatorId(): ?int
    {
        return $this->isImpersonatingEmployee(request()) ? $this->impersonatorId(request()) : null;
    }

    /** Admin id to stamp on student-side audit rows while viewing the Student Portal as a student. */
    public function currentStudentImpersonatorId(): ?int
    {
        $id = $this->session(request(), self::KEY_STUDENT_IMPERSONATOR);

        return $id ? (int) $id : null;
    }

    public function startedAt(?Request $request = null): ?Carbon
    {
        $at = $this->session($request ?? request(), self::KEY_STARTED_AT);

        return $at ? Carbon::parse($at) : null;
    }

    public function expiresAt(?Request $request = null): ?Carbon
    {
        return $this->startedAt($request)?->copy()->addMinutes((int) config('impersonation.max_minutes', 60));
    }

    public function hasExpired(?Request $request = null): bool
    {
        $expires = $this->expiresAt($request);

        return $expires !== null && now()->greaterThanOrEqualTo($expires);
    }

    /** What the banner needs (shared Inertia prop `impersonating`); null when not viewing as someone else. */
    public function summary(Request $request): ?array
    {
        if (! $this->isActive($request)) {
            return null;
        }

        $employee = $this->session($request, self::KEY_KIND) !== 'student';
        $user = $request->user();

        return [
            'kind' => $employee ? self::KIND_EMPLOYEE : 'student',
            'name' => $employee ? $user?->name : (string) $this->session($request, 'student_name'),
            'roles' => $employee ? ($user?->roles->pluck('name')->values()->all() ?? []) : ['Student'],
            'reason' => $this->session($request, self::KEY_REASON),
            'started_at' => $this->startedAt($request)?->toIso8601String(),
            'expires_at' => $this->expiresAt($request)?->toIso8601String(),
            'impersonator_name' => User::whereKey($this->impersonatorId($request))->value('name'),
            'rehearsal_enabled' => $employee,
            'allow_real_commit' => (bool) config('impersonation.allow_real_commit'),
            'commit_real' => (bool) $this->session($request, 'impersonation_commit_real'),
            'rehearsed' => (bool) $this->session($request, 'impersonation_rehearsal'),
        ];
    }

    private function session(Request $request, string $key): mixed
    {
        return $request->hasSession() ? $request->session()->get($key) : null;
    }

    private function assertCanStart(User $admin, User $target, string $reason, Request $request): void
    {
        if ($this->isActive($request)) {
            throw ValidationException::withMessages(['user_id' => 'Exit the current proxy session before starting another.']);
        }

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Give a short reason (5–255 characters).']);
        }

        $problem = match (true) {
            $target->id === $admin->id => 'You cannot view as yourself.',
            $target->isSuperAdmin() => 'Administrators cannot be impersonated.',
            $target->status === 'inactive' => 'This account is inactive.',
            $target->isSuspended() => 'This account is suspended.',
            ! User::employees()->whereKey($target->id)->exists() => 'Only employee accounts can be viewed here (students have their own option).',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['user_id' => $problem]);
        }
    }
}
