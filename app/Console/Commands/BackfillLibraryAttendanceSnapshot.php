<?php

namespace App\Console\Commands;

use App\Services\Library\LibraryVisitorResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill sex / grade / section / residency / borrower type on library scans taken
 * before the kiosk started storing a snapshot. Section is taken from the student's
 * enrollment in the school year the scan fell in (falls back to the current section).
 */
class BackfillLibraryAttendanceSnapshot extends Command
{
    protected $signature = 'library:backfill-attendance {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Backfill sex, grade, section and borrower type on historical library attendance scans';

    public function handle(LibraryVisitorResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $years = DB::table('school_years')->get(['id', 'start_date', 'end_date']);
        $sections = DB::table('sections')->pluck('sectionname', 'id');

        $stats = ['student' => 0, 'employee' => 0, 'unknown' => 0];
        $studentCache = [];

        DB::table('library_attendances')->whereNull('borrower_type')->orderBy('id')->chunkById(500, function ($rows) use (
            $resolver, $years, $sections, $apply, &$stats, &$studentCache
        ) {
            foreach ($rows as $row) {
                $snapshot = null;

                if ($row->student_id) {
                    $student = $studentCache[$row->student_id] ??= DB::table('students')->where('id', $row->student_id)->first();
                    if ($student) {
                        $snapshot = $resolver->studentSnapshot($student, (string) $row->pisay_systemid);
                        $snapshot['student_name'] = $row->student_name; // keep what was recorded

                        $day = substr((string) $row->scanned_at, 0, 10);
                        $sy = $years->first(fn ($y) => $day >= $y->start_date && $day <= $y->end_date);
                        if ($sy) {
                            $enrol = DB::table('student_enrollments')
                                ->where('student_id', $student->id)
                                ->where('school_year_id', $sy->id)
                                ->orderByDesc('id')
                                ->first();
                            if ($enrol) {
                                $snapshot['grade_level'] = $enrol->grade_level;
                                $snapshot['section'] = $enrol->section_id ? ($sections[$enrol->section_id] ?? $snapshot['section']) : $snapshot['section'];
                            }
                        }
                    }
                }

                if (! $snapshot) {
                    // Unmatched scan: it may have been an employee ID.
                    $snapshot = $resolver->resolve((string) $row->pisay_systemid);
                    $snapshot['student_name'] = $row->student_name ?: $snapshot['student_name'];
                }

                $stats[$snapshot['borrower_type']]++;

                if ($apply) {
                    DB::table('library_attendances')->where('id', $row->id)->update([
                        'borrower_type'  => $snapshot['borrower_type'],
                        'user_id'        => $snapshot['user_id'],
                        'employee_group' => $snapshot['employee_group'],
                        'sex'            => $snapshot['sex'],
                        'grade_level'    => $snapshot['grade_level'],
                        'section'        => $snapshot['section'],
                        'residency'      => $snapshot['residency'],
                        'student_name'   => $snapshot['student_name'],
                        'student_id'     => $snapshot['student_id'],
                    ]);
                }
            }
        });

        $this->info(($apply ? 'APPLIED' : 'DRY RUN').' — students: '.$stats['student'].', employees: '.$stats['employee'].', unmatched: '.$stats['unknown']);

        return self::SUCCESS;
    }
}
