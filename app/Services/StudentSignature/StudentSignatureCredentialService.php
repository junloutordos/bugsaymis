<?php

namespace App\Services\StudentSignature;

use App\Mail\StudentSignatureChangedMail;
use App\Mail\StudentSignatureProofCodeMail;
use App\Models\Student;
use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureEvent;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * A student's signing secrets: the 6-digit PIN, the lock, and the audit trail. Mirrors the employee
 * DigitalSignatureService::verifyPin / SignatureCredentialService behaviour for a Student.
 */
class StudentSignatureCredentialService
{
    /** Plain-language labels (also the Signature page's "Recent changes"). */
    public const LABELS = [
        'signature.pin_set' => 'Signature PIN set',
        'signature.pin_changed' => 'Signature PIN changed',
        'signature.image_replaced' => 'Signature image replaced',
        'signature.image_removed' => 'Signature image removed',
        'signature.locked' => 'Signing locked',
        'signature.unlocked' => 'Signing unlocked',
        'alp.class_list_signed' => 'Signed the ALP class list',
        'alp.officer_form_signed' => 'Signed an ALP form as an officer',
    ];

    /** Actions that change the credentials themselves (stamp "last changed"). */
    private const CHANGES = ['signature.pin_set', 'signature.pin_changed', 'signature.image_replaced', 'signature.image_removed'];

    public const SESSION_PROOF = StudentProofStamp::SESSION_KEY;
    public const PROOF_MINUTES = StudentProofStamp::MINUTES;
    private const CODE_TRIES = 5;

    public function credentials(Student $student): StudentSignatureCredential
    {
        return StudentSignatureCredential::firstOrCreate(['student_id' => $student->id]);
    }

    public function hasPin(Student $student): bool
    {
        return ! empty(StudentSignatureCredential::where('student_id', $student->id)->value('pin_hash'));
    }

    public function setPin(Student $student, string $pin): void
    {
        $this->credentials($student)->update(['pin_hash' => Hash::make($pin), 'credentials_changed_at' => now()]);
    }

    public function verifyPin(Student $student, string $pin): bool
    {
        $credential = StudentSignatureCredential::where('student_id', $student->id)->first();
        if (! $credential || $credential->locked_at !== null || empty($credential->pin_hash)) {
            return false;
        }

        // Counted atomically BEFORE the hash check: checking first and hitting afterwards lets parallel
        // requests all pass the check and exceed the limit.
        $key = 'student-signature-pin:'.$student->id;
        if (RateLimiter::hit($key, 900) > 5) {
            return false;
        }
        if (! Hash::check($pin, $credential->pin_hash)) {
            return false;
        }
        RateLimiter::clear($key);

        return true;
    }

    /** Five wrong PINs in the last 15 minutes: even the correct PIN is refused until the window passes. */
    public function pinAttemptsExhausted(Student $student): bool
    {
        return RateLimiter::tooManyAttempts('student-signature-pin:'.$student->id, 5);
    }

    /** Current PIN, only when one exists. Shares the signing lockout (5 attempts / 15 minutes). */
    public function assertCurrentPin(Student $student, ?string $pin): void
    {
        if (! $this->hasPin($student)) {
            return;
        }
        if (empty($pin) || ! $this->verifyPin($student, $pin)) {
            throw ValidationException::withMessages(['current_pin' => 'Your current signature PIN is incorrect.']);
        }
    }

    public function isLocked(Student $student): bool
    {
        return StudentSignatureCredential::where('student_id', $student->id)->whereNotNull('locked_at')->exists();
    }

    public function lock(Student $student): void
    {
        if ($this->isLocked($student)) {
            return;
        }
        $this->credentials($student)->update(['locked_at' => now()]);
        $this->recordEvent($student, 'signature.locked');
    }

    public function unlock(Student $student): void
    {
        $this->credentials($student)->update(['locked_at' => null]);
        $this->recordEvent($student, 'signature.unlocked');
    }

    /** Email a one-time code (10 minutes, single use, at most one send per minute) to the school address only. */
    public function sendEmailCode(Student $student): void
    {
        $email = trim((string) $student->student_email);
        if ($email === '') {
            throw ValidationException::withMessages(['code' => 'No school email is on record. Please see the Registrar.']);
        }

        $throttle = 'student-sigcred-send:'.$student->id;
        if (RateLimiter::tooManyAttempts($throttle, 1)) {
            throw ValidationException::withMessages(['code' => 'A code was just sent. Wait a minute before asking for another.']);
        }
        RateLimiter::hit($throttle, 60);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put('student-sigcred.code.'.$student->id, ['hash' => Hash::make($code), 'tries' => 0], now()->addMinutes(self::PROOF_MINUTES));

        Mail::to($email)->send(new StudentSignatureProofCodeMail($student, $code));
    }

    public function verifyEmailCode(Student $student, string $code, Request $request): bool
    {
        $key = 'student-sigcred.code.'.$student->id;
        $entry = Cache::get($key);
        if (! $entry) {
            return false;
        }
        $entry['tries']++;
        if ($entry['tries'] > self::CODE_TRIES) {
            Cache::forget($key);

            return false;
        }
        if (! Hash::check($code, $entry['hash'])) {
            Cache::put($key, $entry, now()->addMinutes(self::PROOF_MINUTES));
            if ($entry['tries'] >= self::CODE_TRIES) {
                Cache::forget($key); // the fifth miss ends it
            }

            return false;
        }

        Cache::forget($key);
        app(StudentProofStamp::class)->put($request, $student);

        return true;
    }

    public function hasFreshProof(Student $student, Request $request): bool
    {
        return app(StudentProofStamp::class)->fresh($request, $student) !== null;
    }

    /**
     * Proof that is fresh AND newer than the lock. A proof given before the owner locked signing (e.g. on a
     * hijacked session) is under 10 minutes old but must not be able to undo that lock.
     */
    public function hasProofSinceLock(Student $student, Request $request): bool
    {
        $proofAt = app(StudentProofStamp::class)->fresh($request, $student);
        if (! $proofAt) {
            return false;
        }
        $lockedAt = StudentSignatureCredential::where('student_id', $student->id)->value('locked_at');

        return $lockedAt === null || $proofAt->gt(Carbon::parse($lockedAt));
    }

    /** Signed "This wasn't me" link from the change notice (7 days). Route: student-portal.signature.lock. */
    public function lockUrl(Student $student): string
    {
        return URL::temporarySignedRoute('student-portal.signature.lock', now()->addDays(7), ['student' => $student->id]);
    }

    public function recordEvent(Student $student, string $action, array $meta = []): void
    {
        StudentSignatureEvent::create([
            'student_id' => $student->id,
            'action' => $action,
            'meta' => $meta ?: null,
            'ip' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 255) ?: null,
        ]);

        if (in_array($action, self::CHANGES, true)) {
            $this->credentials($student)->update(['credentials_changed_at' => now()]);
        }

        $this->notify($student, $action);
    }

    /** Tell the student by email; never blocks the change itself. Carries no PIN or code. */
    private function notify(Student $student, string $action): void
    {
        $email = trim((string) $student->student_email);
        if ($email === '' || ! isset(self::LABELS[$action])) {
            return;
        }
        try {
            $isLock = in_array($action, ['signature.locked', 'signature.unlocked'], true);
            Mail::to($email)->send(new StudentSignatureChangedMail(
                $student,
                self::LABELS[$action],
                $isLock ? null : $this->lockUrl($student),
                now()->timezone('Asia/Manila')->format('M j, Y · g:i A'),
                request()->ip(),
            ));
        } catch (\Throwable $e) {
            logger()->error('Student signature notice failed', ['student_id' => $student->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<array{id:int,label:string,at:string,device:string}> newest first */
    public function activityFor(Student $student, int $limit = 8): array
    {
        return StudentSignatureEvent::where('student_id', $student->id)
            ->whereIn('action', array_keys(self::LABELS))
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'label' => self::LABELS[$e->action],
                'at' => $e->created_at->toIso8601String(),
                'device' => $this->device((string) $e->user_agent),
            ])->all();
    }

    private function device(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Linux') => 'Linux', default => '',
        };

        return trim($browser.($os ? ' on '.$os : ''));
    }
}
