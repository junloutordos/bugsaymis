<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->timestamp('released_at')->nullable()->after('locked_at');
            $table->unsignedBigInteger('released_by')->nullable()->after('released_at');
            $table->timestamp('release_notified_at')->nullable()->after('released_by');
            $table->index(['school_year_id', 'released_at'], 'scm_packets_sy_released_idx');
        });
    }

    public function down(): void
    {
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->dropIndex('scm_packets_sy_released_idx');
            $table->dropColumn(['released_at', 'released_by', 'release_notified_at']);
        });
    }
};
