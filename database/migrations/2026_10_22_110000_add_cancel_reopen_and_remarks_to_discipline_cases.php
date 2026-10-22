<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discipline_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('cancelled_by')->nullable()->after('resolved_at');
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            $table->text('cancel_reason')->nullable()->after('cancelled_at');
            $table->unsignedBigInteger('reopened_by')->nullable()->after('cancel_reason');
            $table->timestamp('reopened_at')->nullable()->after('reopened_by');
            $table->unsignedSmallInteger('reopen_count')->default(0)->after('reopened_at');
        });

        Schema::create('discipline_case_remarks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('discipline_case_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('type', 20)->default('remark');   // remark|cancel|resolve|dismiss|reopen
            $table->text('body');
            $table->string('status_from', 20)->nullable();
            $table->string('status_to', 20)->nullable();
            $table->boolean('visible_to_filer')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discipline_case_remarks');

        Schema::table('discipline_cases', function (Blueprint $table) {
            $table->dropColumn(['cancelled_by', 'cancelled_at', 'cancel_reason', 'reopened_by', 'reopened_at', 'reopen_count']);
        });
    }
};
