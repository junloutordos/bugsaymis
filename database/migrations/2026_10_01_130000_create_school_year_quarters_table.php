<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('school_year_quarters')) {
            Schema::create('school_year_quarters', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_year_id')->constrained('school_years');
                $table->unsignedTinyInteger('quarter');
                // Both nullable: an open-ended side means "no boundary on that side",
                // so a quarter can be entered as soon as one of its dates is known.
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->timestamps();

                $table->unique(['school_year_id', 'quarter']);
            });
        }

        // SY 2026-2027: Q1 ended Sep 30, Q2 starts Oct 5. Remaining boundaries are
        // entered by an admin in the WAT "Quarter Calendar" panel.
        $syId = DB::table('school_years')->where('name', '2026-2027')->value('id');
        if ($syId) {
            $now = now();
            DB::table('school_year_quarters')->insertOrIgnore([
                ['school_year_id' => $syId, 'quarter' => 1, 'start_date' => null, 'end_date' => '2026-09-30', 'created_at' => $now, 'updated_at' => $now],
                ['school_year_id' => $syId, 'quarter' => 2, 'start_date' => '2026-10-05', 'end_date' => null, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('school_year_quarters');
    }
};
