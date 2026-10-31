<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive only (blue/green safe).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_v2_support_items', function (Blueprint $table) {
            // The committee chair's own comments. The member's actual_accomplishment / mov_link are never overwritten.
            $table->text('chair_remarks')->nullable()->after('remarks');
            $table->unsignedBigInteger('chair_rated_by')->nullable()->after('chair_remarks');
            $table->timestamp('chair_rated_at')->nullable()->after('chair_rated_by');
        });

        Schema::table('accomplishments', function (Blueprint $table) {
            $table->foreignId('ipcr_v2_core_item_id')->nullable()->after('ipcr_plan_id')->constrained('ipcr_v2_core_items')->nullOnDelete();
            $table->foreignId('ipcr_v2_support_item_id')->nullable()->after('ipcr_v2_core_item_id')->constrained('ipcr_v2_support_items')->nullOnDelete();
            // Set when the entry was created from a committee board accomplishment update.
            $table->foreignId('committee_task_update_id')->nullable()->after('ipcr_v2_support_item_id')->constrained('committee_task_updates')->nullOnDelete();
            // When the employee pulled this entry into the linked IPCR item's accomplishment / MOV.
            $table->timestamp('pulled_at')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('accomplishments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('committee_task_update_id');
            $table->dropConstrainedForeignId('ipcr_v2_support_item_id');
            $table->dropConstrainedForeignId('ipcr_v2_core_item_id');
            $table->dropColumn('pulled_at');
        });
        Schema::table('ipcr_v2_support_items', function (Blueprint $table) {
            $table->dropColumn(['chair_remarks', 'chair_rated_by', 'chair_rated_at']);
        });
    }
};
