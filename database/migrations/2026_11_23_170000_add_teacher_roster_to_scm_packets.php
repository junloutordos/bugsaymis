<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only (blue-green safe): the subject teachers who must sign a packet's Summary of Grading Sheet, frozen when the
 * packet is submitted. Null on a packet submitted before this existed — it is then derived once, on first need.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->json('teacher_roster')->nullable()->after('sign_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('scm_packets', function (Blueprint $table) {
            $table->dropColumn('teacher_roster');
        });
    }
};
