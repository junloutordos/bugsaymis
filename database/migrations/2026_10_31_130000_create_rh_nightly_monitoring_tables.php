<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0016 — Online Dorm Nightly Monitoring (6 PM Headcount, 7 PM Study Time, 10 PM Lights Off).
 * Additive only (new tables), safe for blue/green. Mirrors the rh_* convention: no DB-level FKs because
 * the legacy `students` table is MyISAM.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per night and hall: the SSD Chief's next-morning confirmation.
        if (! Schema::hasTable('rh_nightly_reviews')) {
            Schema::create('rh_nightly_reviews', function (Blueprint $table) {
                $table->id();
                $table->date('night_date');                        // the evening the duty started (6 PM)
                $table->string('residence_hall', 3);               // BRH | GRH
                $table->string('status', 12)->default('pending')->index(); // pending | confirmed
                $table->unsignedBigInteger('confirmed_by')->nullable()->index();
                $table->timestamp('confirmed_at')->nullable();
                $table->text('review_remarks')->nullable();
                $table->boolean('confirmed_pin_verified')->default(false);
                $table->timestamp('notified_at')->nullable();       // 8:00 AM notice sent to the SSD Chief
                $table->timestamps();

                $table->unique(['night_date', 'residence_hall']);
            });
        }

        // One row per night, hall and form.
        if (! Schema::hasTable('rh_nightly_records')) {
            Schema::create('rh_nightly_records', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rh_nightly_review_id')->index();
                $table->date('night_date');
                $table->string('residence_hall', 3);
                $table->string('form_type', 12);                    // headcount | study_time | lights_off
                $table->timestamp('submitted_at');                  // server time, never taken from the client
                $table->boolean('is_late')->default(false);
                $table->text('remarks')->nullable();
                $table->json('photo_keys')->nullable();             // private S3 keys
                $table->unsignedBigInteger('referrer_id')->nullable();
                $table->unsignedBigInteger('checked_by_user_id')->nullable();
                $table->string('checked_by_name', 150);              // "Checked / Monitored by", as written
                $table->unsignedBigInteger('submitted_by')->index(); // the logged-in account
                $table->unsignedSmallInteger('present_count')->nullable();
                $table->unsignedSmallInteger('absent_count')->nullable();
                $table->timestamps();

                $table->unique(['night_date', 'residence_hall', 'form_type'], 'rh_nightly_records_unique');
            });
        }

        // Headcount only: every dormer's mark. Name and grade are snapshots so history never depends on the roster.
        if (! Schema::hasTable('rh_nightly_headcount_lines')) {
            Schema::create('rh_nightly_headcount_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rh_nightly_record_id')->index();
                $table->unsignedBigInteger('rh_intern_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('student_name', 191);
                $table->string('grade_section', 100)->nullable();
                $table->string('room_number', 20)->nullable();
                $table->boolean('is_present');
                $table->text('remarks')->nullable();                 // reason, required when absent
                $table->unsignedBigInteger('leave_pass_id')->nullable();
                $table->timestamps();

                $table->unique(['rh_nightly_record_id', 'rh_intern_id'], 'rh_nightly_lines_unique');
            });
        }

        if (! Schema::hasTable('rh_nightly_events')) {
            Schema::create('rh_nightly_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rh_nightly_review_id')->index();
                $table->unsignedBigInteger('rh_nightly_record_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('action', 30);                        // submitted|edited|addendum|confirmed|viewed|exported|notified
                $table->text('note')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rh_nightly_events');
        Schema::dropIfExists('rh_nightly_headcount_lines');
        Schema::dropIfExists('rh_nightly_records');
        Schema::dropIfExists('rh_nightly_reviews');
    }
};
