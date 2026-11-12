<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alp_officers', function (Blueprint $table) {
            $table->string('registrar_remark', 40)->nullable()->after('registrar_status');
        });
    }

    public function down(): void
    {
        Schema::table('alp_officers', function (Blueprint $table) {
            $table->dropColumn('registrar_remark');
        });
    }
};
