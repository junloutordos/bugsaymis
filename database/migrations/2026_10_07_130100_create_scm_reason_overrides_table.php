<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_reason_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedTinyInteger('quarter');
            $table->string('kind', 10);                      // tardies | absences | cutting
            $table->string('reason', 255);                   // lower-cased, trimmed
            $table->unsignedSmallInteger('count');
            $table->string('justification', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'quarter', 'kind', 'reason'], 'scm_reason_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_reason_overrides');
    }
};
