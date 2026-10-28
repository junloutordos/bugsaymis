<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('legacy_route_id', 50)->nullable()->unique()->after('calendar_proposal_id'); // old DTRAK route no., e.g. 2023-04-0432
            $table->timestamp('legacy_imported_at')->nullable()->after('legacy_route_id');
            $table->string('legacy_file_token', 100)->nullable()->after('legacy_imported_at'); // old upload key; the original file was not migrated
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropUnique(['legacy_route_id']);
            $table->dropColumn(['legacy_route_id', 'legacy_imported_at', 'legacy_file_token']);
        });
    }
};
