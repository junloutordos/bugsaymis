<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rc_requests', fn (Blueprint $t) => $t->timestamp('survey_reminded_at')->nullable()->after('released_at'));
    }

    public function down(): void
    {
        Schema::table('rc_requests', fn (Blueprint $t) => $t->dropColumn('survey_reminded_at'));
    }
};
