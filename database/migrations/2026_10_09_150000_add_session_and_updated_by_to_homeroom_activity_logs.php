<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->enum('session', ['whole', 'am', 'pm'])->default('whole')->after('is_off_campus')
                ->comment('Which part of the school day the activity covers');
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('homeroom_activity_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn('session');
        });
    }
};
