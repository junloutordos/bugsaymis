<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_leave_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 10);                       // full | partial
            $table->date('date_from')->nullable();            // null only for legacy rows awaiting details
            $table->date('date_to')->nullable();
            $table->string('basis', 10);                      // system | manual | legacy
            $table->unsignedBigInteger('leave_application_id')->nullable();
            $table->string('reference', 255)->nullable();     // office order / memo no. (manual basis)
            $table->string('approving_authority', 255)->nullable();
            $table->date('approved_on')->nullable();
            $table->string('document_path', 500)->nullable(); // S3 key, optional signed-order scan
            $table->string('document_name', 255)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('leave_application_id')->references('id')->on('leave_applications')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['user_id', 'date_from', 'date_to']);
        });

        // Everyone already toggled "on study leave" is treated as Full-time with the
        // details still to be completed by HR (no dates yet, so nothing is plotted).
        $now = now();
        $rows = DB::table('users')->where('on_study_leave', true)->pluck('id')->map(fn ($id) => [
            'user_id' => $id, 'type' => 'full', 'basis' => 'legacy',
            'remarks' => 'Migrated from the Faculty List study-leave toggle; details to be completed.',
            'created_at' => $now, 'updated_at' => $now,
        ])->all();
        if ($rows) {
            DB::table('study_leave_periods')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('study_leave_periods');
    }
};
