<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activity days: homeroom is held but subject classes are not, so a teacher's
     * "absent" next to a homeroom "present" is not a suspected cut. A null grade_level
     * is campus-wide. Additive-only — safe for blue-green deployment.
     */
    public function up(): void
    {
        Schema::create('attendance_cut_exemptions', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedTinyInteger('grade_level')->nullable()->comment('NULL = campus-wide');
            $table->string('reason');
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['date', 'grade_level'], 'cut_exempt_date_grade_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_cut_exemptions');
    }
};
