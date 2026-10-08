<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Pooled slots (Elective, Math N, PEHM) join every subject name with "|" and overflowed varchar(255) for Grade 10.
    public function up(): void
    {
        Schema::table('scm_subject_group_items', function (Blueprint $table) {
            $table->text('patterns')->change();
        });
    }

    public function down(): void
    {
        Schema::table('scm_subject_group_items', function (Blueprint $table) {
            $table->string('patterns')->change();
        });
    }
};
