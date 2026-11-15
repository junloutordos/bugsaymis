<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dyna_user_settings', function (Blueprint $table) {
            $table->boolean('briefing_enabled')->default(true)->after('confirm_mode');
            $table->date('briefing_seen_on')->nullable()->after('briefing_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('dyna_user_settings', function (Blueprint $table) {
            $table->dropColumn(['briefing_enabled', 'briefing_seen_on']);
        });
    }
};
