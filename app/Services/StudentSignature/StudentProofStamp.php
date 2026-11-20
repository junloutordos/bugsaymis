<?php

namespace App\Services\StudentSignature;

use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Where "this student just proved it is them (emailed code)" is remembered.
 * - Web portal (a session): stored in the session together with the student id, so a different student signing in
 *   on the same browser session never inherits it.
 * - AtlasGo (stateless bearer token): stored in the cache per access token and student; another token never sees it
 *   and a revoked token's entry is simply never read again.
 */
class StudentProofStamp
{
    public const SESSION_KEY = 'student_sigcred_proof_at';
    public const MINUTES = 10;

    public function put(Request $request, Student $student): void
    {
        $now = now()->toIso8601String();
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $student->id.'|'.$now);

            return;
        }
        Cache::put($this->cacheKey($request, $student), $now, now()->addMinutes(self::MINUTES));
    }

    /** When proof was given for THIS student on THIS session/token (any age), or null. */
    public function get(Request $request, Student $student): ?Carbon
    {
        if ($request->hasSession()) {
            $value = (string) $request->session()->get(self::SESSION_KEY, '');
            if (! str_contains($value, '|')) {
                return null;
            }
            [$studentId, $at] = explode('|', $value, 2);

            return (int) $studentId === (int) $student->id ? Carbon::parse($at) : null;
        }
        $at = Cache::get($this->cacheKey($request, $student));

        return $at ? Carbon::parse($at) : null;
    }

    /** Proof given within the last 10 minutes, or null. */
    public function fresh(Request $request, Student $student): ?Carbon
    {
        $at = $this->get($request, $student);

        return $at && $at->gt(now()->subMinutes(self::MINUTES)) ? $at : null;
    }

    public function forget(Request $request, Student $student): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);

            return;
        }
        Cache::forget($this->cacheKey($request, $student));
    }

    private function cacheKey(Request $request, Student $student): string
    {
        $tokenId = $request->user()?->currentAccessToken()?->id ?? 'none';

        return 'student-sigproof:'.$tokenId.':'.$student->id;
    }
}
