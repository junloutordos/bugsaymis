<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->mergeDuplicateRosterRows();

        // MySQL runs the drop and the add as separate DDL statements that
        // auto-commit, so a failure between them leaves the old index gone.
        // Check first so a re-run resumes cleanly instead of failing on a
        // half-applied earlier attempt.
        $dropOldIndex = Schema::hasIndex('class_record_students', 'crstud_quarter_student_idx');
        $addUnique = ! Schema::hasIndex('class_record_students', 'crstud_quarter_student_unique');

        Schema::table('class_record_students', function (Blueprint $table) use ($dropOldIndex, $addUnique) {
            if ($dropOldIndex) {
                $table->dropIndex('crstud_quarter_student_idx');
            }
            if ($addUnique) {
                $table->unique(['class_record_quarter_id', 'student_id'], 'crstud_quarter_student_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('class_record_students', function (Blueprint $table) {
            $table->dropUnique('crstud_quarter_student_unique');
            $table->index(['class_record_quarter_id', 'student_id'], 'crstud_quarter_student_idx');
        });
    }

    /**
     * Repairs a check-then-insert race in the old
     * ClassRecordStudentController::upsert() that let two active roster
     * rows exist for the same student in the same quarter (e.g. two
     * co-teachers on a shared record saving within the same second),
     * splitting that student's scores/attendance across both rows.
     *
     * Keeps the earliest-created row per (quarter, student) group as the
     * "keeper", merges every later duplicate's scores/attendance into it
     * (fill a still-ungraded keeper cell; on a real conflict a non-zero
     * score beats a zero placeholder; a genuine both-non-zero disagreement
     * is left untouched for a human to resolve), then deactivates and
     * detaches (student_id = NULL) the duplicate. Never deletes anything. Idempotent — a no-op wherever no
     * duplicates exist.
     */
    private function mergeDuplicateRosterRows(): void
    {
        $groups = DB::table('class_record_students')
            ->select('class_record_quarter_id', 'student_id', DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('student_id')
            ->groupBy('class_record_quarter_id', 'student_id')
            ->having('cnt', '>', 1)
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('class_record_students')
                ->where('class_record_quarter_id', $group->class_record_quarter_id)
                ->where('student_id', $group->student_id)
                ->orderBy('id')
                ->get();

            $keeper = $rows->first();

            foreach ($rows->slice(1) as $loser) {
                $this->mergeScores($keeper->id, $loser->id);
                $this->mergeAttendance($keeper->id, $loser->id);

                // Deactivate AND detach: the unique index below counts inactive
                // rows too, so a duplicate still pointing at the student would
                // make it unbuildable. NULLs never collide in a unique index,
                // and every score/attendance row stays on the (kept) loser.
                DB::table('class_record_students')->where('id', $loser->id)->update([
                    'is_active' => false,
                    'student_id' => null,
                ]);
            }
        }
    }

    private function mergeScores(int $keeperId, int $loserId): void
    {
        $loserScores = DB::table('class_record_scores')->where('class_record_student_id', $loserId)->get();

        foreach ($loserScores as $loserScore) {
            $keeperScore = DB::table('class_record_scores')
                ->where('class_record_student_id', $keeperId)
                ->where('class_record_assessment_id', $loserScore->class_record_assessment_id)
                ->first();

            if (! $keeperScore) {
                DB::table('class_record_scores')->insert([
                    'class_record_student_id' => $keeperId,
                    'class_record_assessment_id' => $loserScore->class_record_assessment_id,
                    'score' => $loserScore->score,
                    'created_at' => $loserScore->created_at,
                    'updated_at' => now(),
                ]);

                continue;
            }

            // Fill a still-ungraded keeper cell from the loser's graded value.
            if ($keeperScore->score === null && $loserScore->score !== null) {
                DB::table('class_record_scores')->where('id', $keeperScore->id)->update([
                    'score' => $loserScore->score,
                    'updated_at' => now(),
                ]);

                continue;
            }

            // Both graded and disagree: a real, non-zero score beats a zero
            // placeholder from the duplicate row. Anything else (equal, or
            // both non-zero and different) is left as the keeper's value —
            // a genuine both-non-zero conflict needs a human to resolve.
            if ($keeperScore->score !== null && (float) $keeperScore->score === 0.0
                && $loserScore->score !== null && (float) $loserScore->score !== 0.0) {
                DB::table('class_record_scores')->where('id', $keeperScore->id)->update([
                    'score' => $loserScore->score,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function mergeAttendance(int $keeperId, int $loserId): void
    {
        $loserRecords = DB::table('class_record_attendance_records')
            ->where('class_record_student_id', $loserId)
            ->get();

        foreach ($loserRecords as $loserRecord) {
            $exists = DB::table('class_record_attendance_records')
                ->where('class_record_student_id', $keeperId)
                ->where('class_record_attendance_date_id', $loserRecord->class_record_attendance_date_id)
                ->exists();

            if (! $exists) {
                DB::table('class_record_attendance_records')->insert([
                    'class_record_attendance_date_id' => $loserRecord->class_record_attendance_date_id,
                    'class_record_student_id' => $keeperId,
                    'status' => $loserRecord->status,
                    'synced_from_homeroom' => $loserRecord->synced_from_homeroom,
                    'incomplete_uniform' => $loserRecord->incomplete_uniform,
                    'created_at' => $loserRecord->created_at,
                    'updated_at' => now(),
                ]);
            }
            // else: keeper already has a record for that date — keep it.
        }
    }
};
