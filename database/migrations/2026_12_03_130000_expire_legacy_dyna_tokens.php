<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Security assessment 2026-12-02. Dyna (staff) sign-ins were issued with no expiry; new ones now last 90 days. Existing
 * ones get 30 more days so nobody is signed out on deploy. Data-only; ICT-agent and AtlasGo tokens are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->whereNull('expires_at')
            ->where('tokenable_type', \App\Models\User::class)
            ->where('abilities', 'like', '%"dyna"%')
            ->update(['expires_at' => now()->addDays(30)]);
    }

    public function down(): void
    {
        // Irreversible by design: restoring "never expires" would bring the weakness back.
    }
};
