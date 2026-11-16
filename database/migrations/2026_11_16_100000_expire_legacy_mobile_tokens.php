<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security audit 2026-11-15. Student and parent (AtlasGo) Sanctum tokens used to be issued with no expiry; new ones now
 * expire after 90 days. This bounds the ones already out there without logging active users out the moment it deploys:
 *   - not used for 90+ days (or never used and older than 90 days)  -> expires now (nobody is relying on it);
 *   - everything else                                                -> created_at + 90 days, but never sooner than 14 days from now.
 * Data-only and additive: old (blue) code keeps working during the blue-green overlap. Employee, Dyna and ICT-agent tokens are untouched.
 */
return new class extends Migration
{
    private const TYPES = [\App\Models\Student::class, \App\Models\StudentAttendance\ParentContact::class];

    public function up(): void
    {
        $base = fn () => DB::table('personal_access_tokens')->whereNull('expires_at')->whereIn('tokenable_type', self::TYPES);

        // Abandoned: dead now.
        $base()->where(function ($q) {
            $q->where('last_used_at', '<', now()->subDays(90))
              ->orWhere(fn ($n) => $n->whereNull('last_used_at')->where('created_at', '<', now()->subDays(90)));
        })->update(['expires_at' => now()]);

        // Still in use: bounded, with a 14-day grace.
        $base()->update(['expires_at' => DB::raw('GREATEST(DATE_ADD(COALESCE(created_at, NOW()), INTERVAL 90 DAY), DATE_ADD(NOW(), INTERVAL 14 DAY))')]);
    }

    public function down(): void
    {
        // Irreversible by design: expiring a token cannot be undone, and restoring "never expires" would reintroduce the weakness.
    }
};
