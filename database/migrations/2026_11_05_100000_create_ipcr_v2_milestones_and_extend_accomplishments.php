<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IPCR V2 progress monitoring, phase 2. Additive only (blue-green safe): a new milestones table (planned, dated
 * deliverables of one core or support item) and two nullable columns on the My Accomplishments diary so an entry can
 * carry a quantity and point at the milestone it contributes to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ipcr_v2_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ipcr_v2_core_item_id')->nullable()->constrained('ipcr_v2_core_items')->cascadeOnDelete();
            $table->foreignId('ipcr_v2_support_item_id')->nullable()->constrained('ipcr_v2_support_items')->cascadeOnDelete();
            $table->string('title', 200);
            $table->date('due_date')->nullable();
            $table->decimal('quantity', 10, 2)->nullable();
            // not_started | in_progress | done | blocked — "overdue" is computed, never stored.
            $table->string('status', 20)->default('not_started');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['ipcr_v2_core_item_id', 'status'], 'ipcr_v2_ms_core_status_idx');
            $table->index(['ipcr_v2_support_item_id', 'status'], 'ipcr_v2_ms_support_status_idx');
        });

        Schema::table('accomplishments', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)->nullable()->after('description');
            $table->foreignId('milestone_id')->nullable()->after('quantity')->constrained('ipcr_v2_milestones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('accomplishments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('milestone_id');
            $table->dropColumn('quantity');
        });

        Schema::dropIfExists('ipcr_v2_milestones');
    }
};
