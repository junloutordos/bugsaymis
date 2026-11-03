<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->timestamp('corrected_at')->nullable()->after('issued_at');
            $table->unsignedBigInteger('corrected_by')->nullable()->after('corrected_at');
            $table->timestamp('voided_at')->nullable()->after('corrected_by');
            $table->unsignedBigInteger('voided_by')->nullable()->after('voided_at');
            $table->string('void_reason', 500)->nullable()->after('voided_by');
            $table->index('voided_at');
        });

        Schema::create('class_admission_slip_corrections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('slip_id')->index();
            $table->string('action', 10); // correct | void
            $table->unsignedBigInteger('user_id')->nullable();
            $table->text('reason');
            $table->json('changes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_admission_slip_corrections');

        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->dropIndex(['voided_at']);
            $table->dropColumn(['corrected_at', 'corrected_by', 'voided_at', 'voided_by', 'void_reason']);
        });
    }
};
