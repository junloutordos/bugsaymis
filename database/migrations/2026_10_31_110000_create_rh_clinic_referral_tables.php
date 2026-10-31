<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SWR-2026-0017 — Online Dormers Clinic Referral.
 * Additive only (new tables), safe for blue/green. Mirrors the rh_* convention: no DB-level FKs
 * because the legacy `students` table is MyISAM.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rh_clinic_referrers')) {
            Schema::create('rh_clinic_referrers', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('role_label', 40);               // Dorm Manager | Dorm Staff | Dorm Volunteer
                $table->string('residence_hall', 3)->nullable(); // BRH | GRH | null = both
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();
            });

            // Section 6 of the approved workflow document.
            $now = now();
            $rows = [
                ['Christian Steven C. Dairo', 'Dorm Manager', 'BRH'],
                ['Glaizaryl Anne B. Salino', 'Dorm Manager', 'GRH'],
                ['Cheryl Gayon', 'Dorm Staff', null],
                ['Bhabie Jane Soquite', 'Dorm Staff', null],
                ['Dominguez', 'Dorm Volunteer', null],
                ['Sionosa', 'Dorm Volunteer', null],
                ['Bedayo', 'Dorm Volunteer', null],
                ['Gutierrez', 'Dorm Volunteer', null],
                ['Salas', 'Dorm Volunteer', null],
            ];
            foreach ($rows as [$name, $label, $hall]) {
                DB::table('rh_clinic_referrers')->insert([
                    'name' => $name, 'role_label' => $label, 'residence_hall' => $hall,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (! Schema::hasTable('rh_clinic_referrals')) {
            Schema::create('rh_clinic_referrals', function (Blueprint $table) {
                $table->id();
                $table->string('reference_no', 24)->nullable()->unique();
                $table->char('batch_uuid', 36)->index();          // rows filed in one "Add another dormer" session

                // Dormer + snapshots (so listings/search/print never need the legacy students table)
                $table->unsignedBigInteger('rh_intern_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('student_name', 191);
                $table->string('grade_section', 100)->nullable();
                $table->string('residence_hall', 3)->nullable()->index();

                // Form 1
                $table->dateTime('referred_at')->index();
                $table->text('complaints');
                $table->text('intervention');
                $table->text('remarks')->nullable();
                $table->json('photo_keys')->nullable();           // private S3 keys, served through an authorised route
                $table->unsignedBigInteger('referred_by_user_id')->nullable()->index();
                $table->unsignedBigInteger('referrer_id')->nullable()->index();
                $table->string('referred_by_name', 150);
                $table->unsignedBigInteger('referred_to_user_id')->index();
                $table->unsignedBigInteger('submitted_by')->index();

                $table->string('status', 20)->default('pending')->index(); // pending | acknowledged | concurred

                // Form 2 — Clinic Nurse acknowledgment
                $table->unsignedBigInteger('acknowledged_by')->nullable()->index();
                $table->dateTime('acknowledged_at')->nullable();
                $table->text('acknowledgment_remarks')->nullable();
                $table->boolean('acknowledged_pin_verified')->default(false);

                // Form 3 — SSD Chief concurrence
                $table->unsignedBigInteger('concurred_by')->nullable()->index();
                $table->dateTime('concurred_at')->nullable();
                $table->text('concurrence_remarks')->nullable();
                $table->boolean('concurred_pin_verified')->default(false);

                // Reminder bookkeeping (8:00 AM command)
                $table->dateTime('nurse_notified_at')->nullable();
                $table->unsignedTinyInteger('reminder_count')->default(0);
                $table->dateTime('escalated_at')->nullable();

                $table->timestamps();

                $table->index(['status', 'referred_at']);
            });
        }

        if (! Schema::hasTable('rh_clinic_referral_events')) {
            Schema::create('rh_clinic_referral_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rh_clinic_referral_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('action', 30);                      // submitted|edited|addendum|acknowledged|concurred|viewed|reminded|escalated|exported
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20)->nullable();
                $table->text('note')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rh_clinic_referral_events');
        Schema::dropIfExists('rh_clinic_referrals');
        Schema::dropIfExists('rh_clinic_referrers');
    }
};
