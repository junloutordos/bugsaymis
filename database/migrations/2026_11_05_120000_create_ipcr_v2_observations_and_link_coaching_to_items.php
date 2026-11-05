<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IPCR V2 progress monitoring, phase 4. Additive only (blue-green safe):
 *   - ipcr_v2_observations: the rater's running notes about a ratee (optionally about one target). Private to the
 *     author unless shared_with_ratee is set.
 *   - nullable item links on ipcr_v2_coaching_sessions so a session can be about one target.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ipcr_v2_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ipcr_v2_id')->constrained('ipcr_v2_records')->cascadeOnDelete();
            $table->foreignId('ipcr_v2_core_item_id')->nullable()->constrained('ipcr_v2_core_items')->nullOnDelete();
            $table->foreignId('ipcr_v2_support_item_id')->nullable()->constrained('ipcr_v2_support_items')->nullOnDelete();
            $table->date('observed_on');
            $table->text('body');
            $table->boolean('shared_with_ratee')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['ipcr_v2_id', 'observed_on'], 'ipcr_v2_obs_record_date_idx');
        });

        Schema::table('ipcr_v2_coaching_sessions', function (Blueprint $table) {
            $table->foreignId('ipcr_v2_core_item_id')->nullable()->after('ipcr_v2_id')->constrained('ipcr_v2_core_items')->nullOnDelete();
            $table->foreignId('ipcr_v2_support_item_id')->nullable()->after('ipcr_v2_core_item_id')->constrained('ipcr_v2_support_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ipcr_v2_coaching_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ipcr_v2_support_item_id');
            $table->dropConstrainedForeignId('ipcr_v2_core_item_id');
        });
        Schema::dropIfExists('ipcr_v2_observations');
    }
};
