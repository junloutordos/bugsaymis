<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0057 — Online Good Housekeeping Checklist (PSHS-00-F-RHU-05).
 * One batch = every room of one hall for one day, submitted together and conformed by the SSD Chief.
 * Additive only: existing rh_housekeeping_checks rows keep working (batch_id stays NULL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rh_housekeeping_batches', function (Blueprint $table) {
            $table->id();
            $table->string('residence_hall', 3);                  // BRH | GRH
            $table->date('batch_date');
            $table->string('status', 20)->default('draft');       // draft | submitted | returned | conformed
            $table->unsignedSmallInteger('cycle')->default(1);    // +1 each time the Chief returns rooms
            $table->unsignedBigInteger('inspected_by_referrer_id')->nullable();
            $table->string('inspected_by_name', 150)->nullable(); // frozen at submit
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->boolean('is_late')->default(false);           // submitted outside 6:00–8:00 AM
            $table->boolean('submit_pin_verified')->default(false);
            $table->unsignedBigInteger('reviewed_by')->nullable()->index(); // SSD Chief who conformed or returned
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_remarks')->nullable();
            $table->boolean('review_pin_verified')->default(false);
            $table->timestamp('reminded_at')->nullable();         // 8:00 AM missed-day reminder sent
            $table->timestamps();

            $table->unique(['residence_hall', 'batch_date']);
            $table->index('status');
        });

        Schema::table('rh_housekeeping_checks', function (Blueprint $table) {
            $table->unsignedBigInteger('batch_id')->nullable()->after('rh_room_id')->index();
            $table->boolean('is_returned')->default(false)->after('passed');
            $table->text('return_remarks')->nullable()->after('is_returned');
        });
    }

    public function down(): void
    {
        Schema::table('rh_housekeeping_checks', function (Blueprint $table) {
            $table->dropColumn(['batch_id', 'is_returned', 'return_remarks']);
        });
        Schema::dropIfExists('rh_housekeeping_batches');
    }
};
