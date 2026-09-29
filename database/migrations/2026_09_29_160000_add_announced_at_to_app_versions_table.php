<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_versions', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable()->after('is_visible');
        });

        // Backfill existing rows to their own release date, so only genuinely
        // NEW versions created after this migration are ever eligible for the
        // new release-notification email (see NotifyVersionRelease command).
        DB::table('app_versions')
            ->whereNull('announced_at')
            ->update(['announced_at' => DB::raw('date')]);
    }

    public function down(): void
    {
        Schema::table('app_versions', function (Blueprint $table) {
            $table->dropColumn('announced_at');
        });
    }
};
