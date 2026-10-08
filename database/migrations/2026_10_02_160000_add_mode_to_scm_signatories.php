<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scm_signatories', function (Blueprint $table) {
            // auto = resolve the name from the org structure (designations / division chiefs); manual = use the typed name.
            $table->string('mode', 10)->default('auto')->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('scm_signatories', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
