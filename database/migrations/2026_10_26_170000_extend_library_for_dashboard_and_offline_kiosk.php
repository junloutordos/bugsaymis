<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * All additive/nullable so blue (old) code keeps working during a deploy.
     *
     * library_attendances: scan-time snapshot (who/sex/grade/section/residency) so the
     * dashboard and reports no longer depend on today's enrollment, plus a client uuid
     * so offline-queued scans can be replayed without creating duplicates.
     *
     * borrowings.archived_at: Records Management archive flag.
     */
    public function up(): void
    {
        Schema::table('library_attendances', function (Blueprint $table) {
            $table->string('borrower_type', 20)->nullable()->after('student_name');
            $table->unsignedBigInteger('user_id')->nullable()->after('borrower_type');
            $table->string('employee_group', 20)->nullable()->after('user_id');
            $table->string('sex', 10)->nullable()->after('employee_group');
            $table->unsignedTinyInteger('grade_level')->nullable()->after('sex');
            $table->string('section', 100)->nullable()->after('grade_level');
            $table->string('residency', 30)->nullable()->after('section');
            $table->string('client_uuid', 40)->nullable()->unique()->after('residency');
            $table->index('scanned_at', 'lib_att_scanned_idx');
        });

        Schema::table('borrowings', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('remarks');
            $table->index(['borrow_date'], 'borrowings_borrow_date_idx');
            $table->index(['due_date'], 'borrowings_due_date_idx');
        });

        // Comment 1: "Instructional Materials" is now "Research Papers".
        DB::table('library_collections')
            ->where('collection_type', 'Instructional Materials')
            ->update(['collection_type' => 'Research Papers']);
    }

    public function down(): void
    {
        DB::table('library_collections')
            ->where('collection_type', 'Research Papers')
            ->update(['collection_type' => 'Instructional Materials']);

        Schema::table('borrowings', function (Blueprint $table) {
            $table->dropIndex('borrowings_due_date_idx');
            $table->dropIndex('borrowings_borrow_date_idx');
            $table->dropColumn('archived_at');
        });

        Schema::table('library_attendances', function (Blueprint $table) {
            $table->dropIndex('lib_att_scanned_idx');
            $table->dropUnique(['client_uuid']);
            $table->dropColumn([
                'borrower_type', 'user_id', 'employee_group', 'sex',
                'grade_level', 'section', 'residency', 'client_uuid',
            ]);
        });
    }
};
