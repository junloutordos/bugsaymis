<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every change is guarded separately so a partially-applied run can resume.
    public function up(): void
    {
        $columns = [
            'billable_minutes' => fn (Blueprint $t) => $t->unsignedInteger('billable_minutes')->nullable()->after('duration_ms'),
            'charged_minutes' => fn (Blueprint $t) => $t->unsignedInteger('charged_minutes')->default(0)->after('billable_minutes'),
            'transcribe_started_at' => fn (Blueprint $t) => $t->timestamp('transcribe_started_at')->nullable()->after('charged_minutes'),
            'max_duration_ms' => fn (Blueprint $t) => $t->unsignedBigInteger('max_duration_ms')->nullable()->after('transcribe_started_at'),
            'archived_at' => fn (Blueprint $t) => $t->timestamp('archived_at')->nullable()->index()->after('max_duration_ms'),
            'archived_by' => fn (Blueprint $t) => $t->unsignedBigInteger('archived_by')->nullable()->after('archived_at'),
        ];
        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('meetings', $name)) {
                Schema::table('meetings', $add);
            }
        }

        // 'awaiting_confirmation' (21 chars) does not fit the original string(16); widening is safe for old code.
        Schema::table('meetings', fn (Blueprint $t) => $t->string('stage', 32)->nullable()->change());

        if (! Schema::hasTable('meeting_settings')) {
            Schema::create('meeting_settings', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                $t->unsignedInteger('campus_monthly_minutes')->default(3000);
                $t->unsignedInteger('user_monthly_minutes')->default(600);
                $t->unsignedInteger('per_meeting_max_minutes')->default(180);
                $t->unsignedInteger('auto_transcribe_max_minutes')->default(60);
                $t->unsignedInteger('pending_purge_days')->default(14);
                $t->unsignedInteger('idle_minutes')->default(15);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('meeting_usage_alerts')) {
            Schema::create('meeting_usage_alerts', function (Blueprint $t) {
                $t->id();
                $t->string('period', 7);                 // YYYY-MM
                $t->unsignedTinyInteger('threshold');    // 80 | 100
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['period', 'threshold']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_usage_alerts');
        Schema::dropIfExists('meeting_settings');
        foreach (['archived_by', 'archived_at', 'max_duration_ms', 'transcribe_started_at', 'charged_minutes', 'billable_minutes'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
