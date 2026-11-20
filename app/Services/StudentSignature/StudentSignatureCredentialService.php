<?php

namespace App\Services\StudentSignature;

use App\Models\Student;
use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureEvent;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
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
    ];

    /** Actions that change the credentials themselves (stamp "last changed"). */
    private const CHANGES = ['signature.pin_set', 'signature.pin_changed', 'signature.image_replaced', 'signature.image_removed'];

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
