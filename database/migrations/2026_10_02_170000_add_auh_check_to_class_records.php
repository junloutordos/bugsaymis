<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_records', function (Blueprint $table) {
            $table->timestamp('auh_checked_at')->nullable()->after('submitted_at');
            $table->unsignedBigInteger('auh_checked_by_id')->nullable()->after('auh_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('class_records', function (Blueprint $table) {
            $table->dropColumn(['auh_checked_at', 'auh_checked_by_id']);
        });
    }
};
