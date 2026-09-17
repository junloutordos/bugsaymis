<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive-only (blue-green safe) — brings class_admission_slips up to
     * the full PSHS-00-F-REG-22 form: offense count, inclusive date range,
     * a typed attachment (Medical Certificate / Letter from parent-guardian),
     * an immutable subjects/teacher snapshot for the "SUBJECT/S" + "Noted
     * by: Subject Teachers" print lines, the resolved homeroom adviser for
     * the "Noted by: Homeroom Adviser" line, and the full notified-user list
     * (adviser + subject teachers) used to authorize viewing this one slip.
     */
    public function up(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->unsignedSmallInteger('offense_count')->nullable()->after('reason');
            $table->date('inclusive_start_date')->nullable()->after('offense_count');
            $table->date('inclusive_end_date')->nullable()->after('inclusive_start_date');
            $table->enum('attachment_type', ['medical_certificate', 'parent_letter'])->nullable()->after('inclusive_end_date');
            $table->json('subjects_snapshot')->nullable()->after('issued_at');
            $table->unsignedInteger('adviser_id')->nullable()->comment('FK to users.id, resolved at issue time; no constraint')->after('subjects_snapshot');
            $table->json('notified_user_ids')->nullable()->after('adviser_id');
        });
    }

    public function down(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->dropColumn([
                'offense_count',
                'inclusive_start_date',
                'inclusive_end_date',
                'attachment_type',
                'subjects_snapshot',
                'adviser_id',
                'notified_user_ids',
            ]);
        });
    }
};
