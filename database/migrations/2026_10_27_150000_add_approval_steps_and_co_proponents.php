<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Document Tracking approval steps + co-proponents. Everything is additive with defaults that keep
     * every existing type and routing behaving as before (receiver_mode=user, step_kind=action).
     *
     * receiver_mode: user | role | filer_division_chief (resolved when the document is filed)
     * step_kind:     action (record an action, forward) | approval (Approve / Reject)
     */
    public function up(): void
    {
        Schema::table('document_type_routing_steps', function (Blueprint $table) {
            $table->string('receiver_mode', 30)->default('user')->after('assigned_user_id');
            $table->string('step_kind', 20)->default('action')->after('receiver_mode');
            $table->string('decision_label', 60)->nullable()->after('step_kind');
        });

        // Snapshot of the step on each routing, so later edits to the type never rewrite a document's history.
        Schema::table('document_routings', function (Blueprint $table) {
            $table->string('step_kind', 20)->default('action')->after('stage');
            $table->string('step_label', 60)->nullable()->after('step_kind');
            $table->string('decision', 20)->nullable()->after('step_label');   // approved | rejected | skipped | closed
        });

        Schema::create('document_co_proponents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['document_id', 'user_id']);
        });

        Schema::create('calendar_activity_co_proponents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_activity_id')->constrained('calendar_activities')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['calendar_activity_id', 'user_id'], 'cal_act_co_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_activity_co_proponents');
        Schema::dropIfExists('document_co_proponents');
        Schema::table('document_routings', function (Blueprint $table) {
            $table->dropColumn(['step_kind', 'step_label', 'decision']);
        });
        Schema::table('document_type_routing_steps', function (Blueprint $table) {
            $table->dropColumn(['receiver_mode', 'step_kind', 'decision_label']);
        });
    }
};
