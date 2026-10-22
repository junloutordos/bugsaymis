<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * The attendance grid badges a subject "absent" that homeroom contradicts (present/tardy that day),
 * so the subject teacher can settle it as Cut Class, Tardy or Present instead of leaving a guess.
 */
class ClassRecordAttendanceHomeroomConflictTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DATE = '2026-08-18';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    /** Builds the subject row (and optional homeroom row) and returns that row's homeroom_conflict flag from the grid payload. */
    private function conflict(string $subject, ?string $homeroom, string $excused = 'n_a', ?callable $before = null): bool
    {
        $teacher = User::factory()->create();
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);
        $car = $this->makeCutClass($student, self::DATE, $subject, null, $teacher);
        $car->update(['excused_status' => $excused]);
        if ($homeroom !== null) {
            $this->makeHomeroomRecord($student, self::DATE, $homeroom);
        }
        $before && $before($teacher);

        $classRecord = ClassRecord::where('teacher_id', $teacher->id)->firstOrFail();
        $records = $this->actingAs($teacher)
            ->getJson(route('class-records.attendance.index', ['classRecord' => $classRecord->id, 'q' => 1]))
            ->assertOk()->json('records');

        return (bool) array_values($records)[0]['homeroom_conflict'];
    }

    public function test_absent_while_homeroom_says_present_is_a_conflict(): void
    {
        $this->assertTrue($this->conflict('absent', 'present'));
    }

    public function test_absent_while_homeroom_says_tardy_is_a_conflict(): void
    {
        $this->assertTrue($this->conflict('absent', 'tardy'));
    }

    public function test_absent_in_both_is_not_a_conflict(): void
    {
        $this->assertFalse($this->conflict('absent', 'absent'));
    }

    public function test_no_homeroom_record_that_day_is_not_a_conflict(): void
    {
        $this->assertFalse($this->conflict('absent', null));
    }

    public function test_an_activity_day_is_not_a_conflict(): void
    {
        $exempt = fn (User $u) => AttendanceCutExemption::create(['date' => self::DATE, 'grade_level' => null, 'reason' => 'Activity day', 'created_by' => $u->id]);

        $this->assertFalse($this->conflict('absent', 'present', 'n_a', $exempt));
    }

    public function test_an_activity_day_for_another_grade_still_conflicts(): void
    {
        $other = fn (User $u) => AttendanceCutExemption::create(['date' => self::DATE, 'grade_level' => 9, 'reason' => 'Activity day', 'created_by' => $u->id]);

        $this->assertTrue($this->conflict('absent', 'present', 'n_a', $other));   // fixture section is grade 8
    }

    public function test_an_explicit_cut_class_is_not_a_conflict(): void
    {
        $this->assertFalse($this->conflict('cut_class', 'present'));
    }

    public function test_an_already_excused_absence_is_not_a_conflict(): void
    {
        $this->assertFalse($this->conflict('absent', 'present', 'excused'));
    }
}
