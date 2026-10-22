<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\User;
use App\Services\SCM\ScmAttendanceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAttendanceSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->teacher = User::factory()->create();
        $this->sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($this->sid);
    }

    private function homeroom(string $date, string $status, string $excused = 'n_a', ?string $remarks = null, bool $incUniform = false): void
    {
        $day = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $this->teacher->id],
        );
        AttendanceRecord::create([
            'homeroom_attendance_date_id' => $day->id, 'student_id' => $this->sid, 'status' => $status,
            'excused_status' => $excused, 'remarks' => $remarks, 'incomplete_uniform' => $incUniform,
        ]);
    }

    /** A subject-level (class record) attendance row for the student; needs a class record from makeScmClassRecord(). */
    private function subjectRow(string $date, string $status, string $excused): void
    {
        $crs = ClassRecordStudent::where('student_id', $this->sid)->firstOrFail();
        $cad = ClassRecordAttendanceDate::firstOrCreate(
            ['class_record_quarter_id' => $crs->class_record_quarter_id, 'date' => $date], ['sort_order' => 1],
        );
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $cad->id, 'class_record_student_id' => $crs->id,
            'status' => $status, 'excused_status' => $excused,
        ]);
    }

    private function exempt(string $date, ?int $grade = null): void
    {
        AttendanceCutExemption::create(['date' => $date, 'grade_level' => $grade, 'reason' => 'Activity day', 'created_by' => $this->teacher->id]);
    }

    /** Subject says absent, homeroom says present on $date → a suspected cut. */
    private function suspectedCut(string $date): void
    {
        $this->subjectRow($date, 'absent', 'n_a');
        $this->homeroom($date, 'present');
    }

    private function forQuarter(): array
    {
        return app(ScmAttendanceSource::class)->forSection($this->section->id, [$this->sid], '2026-07-01', '2026-09-30');
    }

    public function test_tardies_and_absences_are_split_by_excused_status_with_points(): void
    {
        $this->homeroom('2026-07-06', 'tardy', 'excused');
        $this->homeroom('2026-07-07', 'tardy', 'unexcused');
        $this->homeroom('2026-07-08', 'tardy', 'n_a');                     // n_a counts as unexcused until a slip resolves it
        $this->homeroom('2026-07-09', 'absent', 'unexcused');
        $this->homeroom('2026-07-10', 'absent', 'excused');
        $this->homeroom('2026-07-13', 'present', 'n_a', null, true);       // incomplete uniform

        $this->assertSame(
            ['ET' => 1, 'UT' => 2, 'ECC' => 0, 'UCC' => 0, 'EA' => 1, 'UA' => 1, 'inc_uniform' => 1, 'points' => 1.4],   // 2×0.2 + 1×1.0
            $this->forQuarter()[$this->sid]['2026-07'],
        );
    }

    public function test_cutting_is_split_by_excused_and_a_suspected_mismatch_counts_once_as_unexcused(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->subjectRow('2026-08-03', 'cut_class', 'excused');           // ECC
        $this->subjectRow('2026-08-04', 'cut_class', 'n_a');               // UCC
        $this->subjectRow('2026-08-05', 'absent', 'n_a');                  // subject says absent…
        $this->homeroom('2026-08-05', 'present');                          // …but homeroom says present → suspected cutting (UCC)
        $this->subjectRow('2026-08-06', 'absent', 'n_a');                  // genuine absence: homeroom also absent
        $this->homeroom('2026-08-06', 'absent', 'unexcused');

        $m = $this->forQuarter()[$this->sid]['2026-08'];

        $this->assertSame(1, $m['ECC']);
        $this->assertSame(2, $m['UCC']);
        $this->assertSame(1, $m['UA']);
        $this->assertSame(2.0, $m['points']);                              // 2×0.5 + 1×1.0
    }

    public function test_unexcused_dates_lists_the_days_behind_each_unexcused_count_per_month(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->subjectRow('2026-08-03', 'cut_class', 'excused');           // excused: not listed
        $this->subjectRow('2026-08-04', 'cut_class', 'n_a');               // UCC
        $this->subjectRow('2026-08-05', 'absent', 'n_a');                  // suspected cut (homeroom present) → UCC
        $this->homeroom('2026-08-05', 'present');
        $this->homeroom('2026-08-06', 'absent', 'unexcused');              // UA
        $this->homeroom('2026-08-07', 'absent', 'excused');                // excused: not listed
        $this->homeroom('2026-07-09', 'tardy', 'unexcused');               // UT
        $this->homeroom('2026-07-10', 'tardy', 'n_a');                     // pending slip counts as unexcused, like the totals

        $dates = app(ScmAttendanceSource::class)->unexcusedDates($this->section->id, [$this->sid], '2026-07-01', '2026-09-30');

        $this->assertSame(['2026-08-04', '2026-08-05'], $dates[$this->sid.'|2026-08|UCC']);
        $this->assertSame(['2026-08-06'], $dates[$this->sid.'|2026-08|UA']);
        $this->assertSame(['2026-07-09', '2026-07-10'], $dates[$this->sid.'|2026-07|UT']);
        $this->assertArrayNotHasKey($this->sid.'|2026-08|ECC', $dates);
        $this->assertCount(3, $dates);
    }

    public function test_exemption_suppresses_a_suspected_cut_on_that_date(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->suspectedCut('2026-08-05');
        $this->exempt('2026-08-05');

        $this->assertSame(0, $this->forQuarter()[$this->sid]['2026-08']['UCC'] ?? 0);
    }

    public function test_grade_exemption_only_applies_to_its_grade(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->suspectedCut('2026-08-05');

        $this->exempt('2026-08-05', 8);                                    // section is grade 7
        $this->assertSame(1, $this->forQuarter()[$this->sid]['2026-08']['UCC']);

        $this->exempt('2026-08-05', 7);
        $this->assertSame(0, $this->forQuarter()[$this->sid]['2026-08']['UCC'] ?? 0);
    }

    public function test_exemption_never_hides_an_asserted_cut_class(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->subjectRow('2026-08-04', 'cut_class', 'n_a');
        $this->exempt('2026-08-04');

        $this->assertSame(1, $this->forQuarter()[$this->sid]['2026-08']['UCC']);
    }

    public function test_campus_and_grade_exemptions_on_the_same_date_do_not_duplicate_or_error(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->suspectedCut('2026-08-05');
        $this->exempt('2026-08-05');
        $this->exempt('2026-08-05', 7);

        $this->assertSame(0, $this->forQuarter()[$this->sid]['2026-08']['UCC'] ?? 0);
        $dates = app(ScmAttendanceSource::class)->unexcusedDates($this->section->id, [$this->sid], '2026-07-01', '2026-09-30');
        $this->assertArrayNotHasKey($this->sid.'|2026-08|UCC', $dates);
    }

    public function test_records_outside_the_quarter_and_students_without_records_are_ignored(): void
    {
        $this->homeroom('2026-11-02', 'absent', 'unexcused');

        $this->assertSame([], $this->forQuarter()[$this->sid] ?? []);
    }

    public function test_reasons_tally_unexcused_remarks_case_insensitively(): void
    {
        $this->homeroom('2026-07-06', 'tardy', 'unexcused', 'Overslept');
        $this->homeroom('2026-07-07', 'tardy', 'unexcused', 'overslept ');
        $this->homeroom('2026-07-08', 'tardy', 'excused', 'traffic');      // excused: ignored
        $this->homeroom('2026-07-09', 'absent', 'unexcused', 'Sick');

        $this->assertSame(
            ['tardies' => ['overslept' => 2], 'absences' => ['sick' => 1], 'cutting' => []],
            app(ScmAttendanceSource::class)->reasonsForSection($this->section->id, '2026-07-01', '2026-09-30'),
        );
    }
}
