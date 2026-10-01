<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discipline_case_attachments', function (Blueprint $table) {
            $table->string('annex_label', 8)->nullable()->after('file_name');
            $table->string('caption', 255)->nullable()->after('annex_label');
        });
    }

    public function down(): void
    {
        Schema::table('discipline_case_attachments', function (Blueprint $table) {
            $table->dropColumn(['annex_label', 'caption']);
        });
    }
};
