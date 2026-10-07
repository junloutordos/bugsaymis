<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumns('class_records', ['acidaa_checked_at', 'acidaa_checked_by_id'])) {
            return;
        }

        Schema::table('class_records', function (Blueprint $table) {
            if (! Schema::hasColumn('class_records', 'acidaa_checked_at')) {
                $table->timestamp('acidaa_checked_at')->nullable()->after('auh_checked_by_id');
            }
            if (! Schema::hasColumn('class_records', 'acidaa_checked_by_id')) {
                $table->unsignedBigInteger('acidaa_checked_by_id')->nullable()->after('acidaa_checked_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('class_records', function (Blueprint $table) {
            $table->dropColumn(['acidaa_checked_at', 'acidaa_checked_by_id']);
        });
    }
};
