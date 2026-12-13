<?php

namespace App\Services\StudentAttendance;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Shared identity checks for the "link my Google account to my PISAY ID"
 * step (mobile GoogleAuthController + web StudentPortal\AuthController).
 *
 * The student types their own PISAY ID after Google-authenticating with
 * their official @crc.pshs.edu.ph address. A typo in that ID used to
 * silently attach the session to a *different* student's record with no
 * verification at all — this guard closes that gap.
 */
class StudentGoogleLinkGuard
{
    /**
     * Returns an error message if $googleEmail is not allowed to claim
     * $student, or null if the link may proceed.
     */
    public static function checkMismatch(object $student, string $googleEmail): ?string
    {
        $onFile = strtolower(trim((string) ($student->student_email ?? '')));
        $incoming = strtolower(trim($googleEmail));

        if ($onFile !== '' && $onFile !== $incoming) {
            return 'That PISAY ID belongs to a different student account. Please double-check the ID and try again.';
        }

        // No email on file to compare against: the address must at least look like this student's
        // (first-name initial + surname, e.g. acastilla2032 for Audree Castilla). Without this, any
        // @crc.pshs.edu.ph account could claim a record whose email was never filled in.
        if ($onFile === '' && ! self::looksLikeStudent($student, $incoming)) {
            return 'That PISAY ID does not match your school email. Please double-check the ID, or contact the Guidance Office if it is correct.';
        }

        return null;
    }

    /**
     * Frees a PISAY ID held by another Google account, but only for the account whose address is
     * on the student's record (a corrected or renamed school email). The old account's app tokens
     * go with it. Returns the addresses that were unlinked.
     *
     * @return array<int,string>
     */
    public static function releaseOutdatedLinks(object $student, string $googleEmail): array
    {
        $incoming = strtolower(trim($googleEmail));

        if (strtolower(trim((string) ($student->student_email ?? ''))) !== $incoming) {
            return [];
        }

        $outdated = DB::table('student_google_links')
            ->where('pisaysystemID', $student->pisaysystemID)
            ->where('google_email', '!=', $incoming);

        $emails = $outdated->pluck('google_email')->all();

        if ($emails !== []) {
            $outdated->delete();
            Student::find($student->id)?->tokens()->delete();
        }

        return $emails;
    }

    /** First-name initial + surname (letters only, accents folded) appear in the email's local part. */
    public static function looksLikeStudent(object $student, string $email): bool
    {
        $letters = fn (string $s) => preg_replace('/[^a-z]/', '', strtolower(\Illuminate\Support\Str::ascii($s)));

        $local = $letters(explode('@', $email)[0]);
        $initial = substr($letters((string) ($student->firstname ?? '')), 0, 1);
        $surname = $letters((string) ($student->lastname ?? ''));
        $firstWord = $letters(preg_split('/\s+/', trim((string) ($student->lastname ?? '')))[0] ?? '');

        if ($local === '' || $initial === '' || $surname === '') {
            return false;
        }

        return str_starts_with($local, $initial)
            && (str_contains($local, $surname) || ($firstWord !== '' && str_contains($local, $firstWord)));
    }

    private const MAX_FAILED_LINKS = 5;

    private const LOCKOUT_SECONDS = 900;

    private static function attemptKey(string $googleEmail): string
    {
        return 'student-link:'.sha1(strtolower(trim($googleEmail)));
    }

    /** Message when this Google account has failed to link too many times, else null. */
    public static function lockedOut(string $googleEmail): ?string
    {
        $key = self::attemptKey($googleEmail);

        if (! RateLimiter::tooManyAttempts($key, self::MAX_FAILED_LINKS)) {
            return null;
        }

        $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

        return "Too many wrong attempts. Try again in {$minutes} minute(s), or contact the Guidance Office.";
    }

    public static function recordFailure(string $googleEmail): void
    {
        RateLimiter::hit(self::attemptKey($googleEmail), self::LOCKOUT_SECONDS);
    }

    public static function clearFailures(string $googleEmail): void
    {
        RateLimiter::clear(self::attemptKey($googleEmail));
    }

    /**
     * Once a link is verified via Google sign-in, backfill the student's
     * official email on file if it was never set.
     */
    public static function backfillEmailIfBlank(object $student, string $googleEmail): void
    {
        $onFile = trim((string) ($student->student_email ?? ''));

        if ($onFile === '') {
            DB::table('students')
                ->where('id', $student->id)
                ->update(['student_email' => strtolower(trim($googleEmail))]);
        }
    }
}
