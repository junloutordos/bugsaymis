<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ERR-2026-0208: the Debate Circle's head officer is the "Prime Minister", not an "ALP President".
    public function up(): void
    {
        if (! Schema::hasColumn('alp_programs', 'head_officer_title')) {
            Schema::table('alp_programs', function (Blueprint $table) {
                $table->string('head_officer_title', 60)->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('alp_programs', 'head_officer_title')) {
            Schema::table('alp_programs', function (Blueprint $table) {
                $table->dropColumn('head_officer_title');
            });
        }
    }
};
