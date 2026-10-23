<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scm_form_interventions')) {
            Schema::create('scm_form_interventions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('packet_id');
                $table->unsignedInteger('student_id');            // legacy INT pk; no FK
                $table->string('subject_key', 80);
                $table->unsignedTinyInteger('sort')->default(0);
                $table->date('intervention_date')->nullable();
                $table->text('intervention');
                $table->string('remarks', 500)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['packet_id', 'student_id', 'subject_key'], 'scm_form_interventions_lookup');
            });
        }

        // The Academic Performance Form is noted by the Academic Unit Head; typed name is set in SCM Settings.
        if (Schema::hasTable('scm_signatories') && ! DB::table('scm_signatories')->where('role_key', 'academic_unit_head')->exists()) {
            DB::table('scm_signatories')->insert([
                'role_key' => 'academic_unit_head', 'display_name' => '', 'title' => 'Academic Unit Head',
                'sort' => max(100, ((int) DB::table('scm_signatories')->max('sort')) + 1),   // after the packet roles, whatever their numbering 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('scm_signatories')->where('role_key', 'academic_unit_head')->delete();
        Schema::dropIfExists('scm_form_interventions');
    }
};
