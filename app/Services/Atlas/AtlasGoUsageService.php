<?php

namespace App\Services\Atlas;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WatchTower's view of who is using the AtlasGo mobile app.
 *
 * AtlasGo issues Sanctum tokens directly against `Student` / `ParentContact`
 * (never `User`), so sign-in and activity come from `personal_access_tokens`:
 * a token exists once the person has signed in, and Sanctum bumps
 * `last_used_at` on every authenticated request.
 */
class AtlasGoUsageService
{
    /** "Active now" window, matching the web Active Users card. */
    private const ONLINE_SECONDS = 5 * 60;

    /** "Recently active" window. */
    private const RECENT_SECONDS = 24 * 60 * 60;

    /** Students counted as enrolled for the sign-in percentage. */
    private const ENROLLED_STATUSES = ['Enrolled', 'Grade13'];

    public function summary(): array
    {
        $now = now()->getTimestamp();

        return [
            'students' => $this->students($now),
            'parents' => $this->parents($now),
            'refreshed_at' => now()->toISOString(),
        ];
    }

    private function students(int $now): array
    {
        $students = Student::query()
            ->whereIn('status', self::ENROLLED_STATUSES)
            ->get(['id', 'lastname', 'firstname', 'middlename']);

        $tokens = $this->tokens(Student::class);

        $pushIds = DB::table('student_device_tokens')
            ->whereNotNull('fcm_token')->where('fcm_token', '<>', '')
            ->pluck('student_id')
            ->merge(
                DB::table('student_credentials')
                    ->whereNotNull('fcm_device_token')->where('fcm_device_token', '<>', '')
                    ->pluck('student_id')
            )
            ->flip();

        $rows = $students->map(fn (Student $s) => $this->row(
            id: $s->id,
            name: $s->full_name,
            token: $tokens[$s->id] ?? null,
            push: $pushIds->has($s->id),
            now: $now,
        ));

        return $this->group($rows);
    }

    private function parents(int $now): array
    {
        $parents = ParentContact::query()
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
            ->with('students:students.id,students.lastname,students.firstname')
            ->get(['id', 'name', 'fcm_device_token', 'notify_push']);

        $tokens = $this->tokens(ParentContact::class);

        $rows = $parents->map(function (ParentContact $p) use ($tokens, $now) {
            $row = $this->row(
                id: $p->id,
                name: $p->name,
                token: $tokens[$p->id] ?? null,
                push: filled($p->fcm_device_token) && $p->notify_push,
                now: $now,
            );
            $row['children'] = $p->students
                ->map(fn ($s) => mb_strtoupper(trim("{$s->lastname}, {$s->firstname}")))
                ->values()
                ->all();

            return $row;
        });

        return $this->group($rows);
    }

    /** Latest sign-in and latest activity per person, keyed by tokenable id. */
    private function tokens(string $tokenableType): array
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', $tokenableType)
            ->groupBy('tokenable_id')
            ->selectRaw('tokenable_id, MAX(created_at) as signed_in_at, MAX(last_used_at) as last_used_at')
            ->get()
            ->keyBy('tokenable_id')
            ->all();
    }

    private function row(int $id, string $name, ?object $token, bool $push, int $now): array
    {
        $lastUsed = $token?->last_used_at ? Carbon::parse($token->last_used_at)->getTimestamp() : null;
        $signedInAt = $token?->signed_in_at ? Carbon::parse($token->signed_in_at)->getTimestamp() : null;

        // A token that was never used still proves a sign-in; its created_at is the best "last seen".
        $lastSeen = $lastUsed ?: $signedInAt;

        $status = match (true) {
            $token === null => 'never',
            $lastSeen !== null && $lastSeen >= $now - self::ONLINE_SECONDS => 'online',
            $lastSeen !== null && $lastSeen >= $now - self::RECENT_SECONDS => 'recent',
            default => 'signed_in',
        };

        return [
            'id' => $id,
            'name' => $name,
            'initials' => $this->initials($name),
            'status' => $status,
            'last_seen_at' => $lastSeen ? date('Y-m-d\TH:i:s\Z', $lastSeen) : null,
            'last_seen' => $lastSeen,
            'push' => $push,
        ];
    }

    private function group($rows): array
    {
        $rows = $rows->values();

        $counts = [
            'total' => $rows->count(),
            'signed_in' => $rows->where('status', '!=', 'never')->count(),
            'online' => $rows->where('status', 'online')->count(),
            'active_24h' => $rows->whereIn('status', ['online', 'recent'])->count(),
            'push' => $rows->where('push', true)->count(),
        ];

        // Signed-in people first, newest activity first; never-signed-in people last, A-Z.
        $sorted = $rows->sort(function ($a, $b) {
            $aNever = $a['status'] === 'never';
            $bNever = $b['status'] === 'never';
            if ($aNever !== $bNever) {
                return $aNever <=> $bNever;
            }
            if ($aNever) {
                return strcmp($a['name'], $b['name']);
            }

            return ($b['last_seen'] ?? 0) <=> ($a['last_seen'] ?? 0);
        })->values()->map(function ($r) {
            unset($r['last_seen']);

            return $r;
        });

        return ['counts' => $counts, 'users' => $sorted->all()];
    }

    private function initials(string $name): string
    {
        // Names are "LASTNAME, FIRSTNAME"; parents are free text — take the first two letters of the first two words.
        $words = preg_split('/[\s,]+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);

        return mb_strtoupper(collect($words)->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode(''));
    }
}
