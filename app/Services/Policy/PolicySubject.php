<?php

namespace App\Services\Policy;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The person being asked: an employee account, or a Student Portal session. */
final class PolicySubject
{
    private ?bool $minor = null;

    private function __construct(public readonly string $type, public readonly string $key) {}

    public static function employee(int|string $userId): self
    {
        return new self('employee', (string) $userId);
    }

    public static function student(string $pisaysystemID): self
    {
        return new self('student', $pisaysystemID);
    }

    /** Student Portal routes belong to the student session; everything else to the signed-in employee. */
    public static function fromRequest(Request $request): ?self
    {
        if ($request->is('student-portal', 'student-portal/*')) {
            $id = $request->hasSession() ? $request->session()->get('student_pisaysystemID') : null;

            return $id ? self::student((string) $id) : null;
        }

        $user = $request->user();

        return $user && $user->isEmployeeAccount() ? self::employee($user->id) : null;
    }

    public function isStudent(): bool
    {
        return $this->type === 'student';
    }

    /** A student whose age cannot be worked out is treated as a minor. */
    public function isMinor(): bool
    {
        if (! $this->isStudent()) {
            return false;
        }

        return $this->minor ??= self::minorFromBirthday(
            DB::table('students')->where('pisaysystemID', $this->key)->value('birthday')
        );
    }

    public static function minorFromBirthday(?string $birthday): bool
    {
        if (! $birthday || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $birthday) || str_starts_with($birthday, '0000')) {
            return true;
        }

        return Carbon::parse($birthday)->age < config('policies.adult_age');
    }

    public function id(): string
    {
        return $this->type.':'.$this->key;
    }
}
