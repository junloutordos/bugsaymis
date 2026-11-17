<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only (blue-green safe): a signing cycle on packets, and grade scope + a "base role" on signatories so the
 * Student Conduct Officer can differ for Grades 7–9 and 10–12.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->unsignedSmallInteger('sign_cycle')->default(1)->after('quarter');
        });

        Schema::table('scm_signatories', function (Blueprint $table) {
            $table->unsignedTinyInteger('grade_min')->nullable()->after('user_id');
            $table->unsignedTinyInteger('grade_max')->nullable()->after('grade_min');
            $table->string('base_role', 40)->nullable()->after('role_key');
        });

        $sco = DB::table('scm_signatories')->where('role_key', 'student_conduct_officer')->first();
        if ($sco) {
            DB::table('scm_signatories')->where('id', $sco->id)->update(['grade_min' => 7, 'grade_max' => 9]);
            if (! DB::table('scm_signatories')->where('role_key', 'student_conduct_officer_sh')->exists()) {
                DB::table('scm_signatories')->insert([
                    'role_key' => 'student_conduct_officer_sh', 'base_role' => 'student_conduct_officer',
                    'display_name' => 'KEITH R. SALANG', 'title' => $sco->title, 'mode' => 'manual',
                    'grade_min' => 10, 'grade_max' => 12, 'sort' => ((int) $sco->sort) + 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('scm_signatories')->where('role_key', 'student_conduct_officer_sh')->delete();
        Schema::table('scm_signatories', function (Blueprint $table) {
            $table->dropColumn(['grade_min', 'grade_max', 'base_role']);
        });
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->dropColumn('sign_cycle');
        });
    }
};
