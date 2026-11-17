<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Additive only: old code ignores the column, so blue and green can share the schema during a deploy.
    public function up(): void
    {
        Schema::table('class_record_character_submissions', function (Blueprint $table) {
            $table->unsignedInteger('signature_cycle')->default(1)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('class_record_character_submissions', function (Blueprint $table) {
            $table->dropColumn('signature_cycle');
        });
    }
};
