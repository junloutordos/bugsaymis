<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dtr_records', function (Blueprint $table) {
            $table->boolean('manually_edited_by_admin')->nullable()->after('time_manually_edited')
                ->comment('True if edit() was performed by an Administrator (super admin) rather than HR — used to suppress the "(Manual)" badge label for admin-made corrections');
        });
    }

    public function down(): void
    {
        Schema::table('dtr_records', function (Blueprint $table) {
            $table->dropColumn('manually_edited_by_admin');
        });
    }
};
