<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('software_requests', 'deleted_at')) {
            Schema::table('software_requests', fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable()->after('updated_at'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('software_requests', 'deleted_at')) {
            Schema::table('software_requests', fn (Blueprint $table) => $table->dropColumn('deleted_at'));
        }
    }
};
