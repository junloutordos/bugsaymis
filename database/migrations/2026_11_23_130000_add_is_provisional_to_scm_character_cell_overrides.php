<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ERR-2026-0210: "Fill empty cells" now also fills columns of teachers who have not finished rating. Those fills are
// provisional — the teacher's own rating replaces them once it exists. Additive column; code that does not know it
// (the blue side of a deploy) simply treats every override as final, as before.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('scm_character_cell_overrides', 'is_provisional')) {
            Schema::table('scm_character_cell_overrides', function (Blueprint $table) {
                $table->boolean('is_provisional')->default(false)->after('reason');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('scm_character_cell_overrides', 'is_provisional')) {
            Schema::table('scm_character_cell_overrides', function (Blueprint $table) {
                $table->dropColumn('is_provisional');
            });
        }
    }
};
