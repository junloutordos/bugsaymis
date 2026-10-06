<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('teacher_eval_results', 'released_snapshot')) {
            Schema::table('teacher_eval_results', function (Blueprint $t) {
                // What teachers/AUHs may see, frozen at release (comments they may read + approved remarks).
                $t->json('released_snapshot')->nullable()->after('release_version');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('teacher_eval_results', 'released_snapshot')) {
            Schema::table('teacher_eval_results', fn (Blueprint $t) => $t->dropColumn('released_snapshot'));
        }
    }
};
