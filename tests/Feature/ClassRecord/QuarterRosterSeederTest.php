<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuarterRosterSeederTest extends TestCase
{
    use RefreshDatabase;

    private function makeRecord(bool $currentYear = true, string $type = 'lecture'): ClassRecord
    {
        $sy = SchoolYear::create([
            'name' => $currentYear ? '2025-2026' : '2024-2025',
            'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => $currentYear, 'status' => 'active',
        ]);
        $option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $section = Section::create([
            'levelid' => 8, 'sectionname' => 'S-'.uniqid(), 'syid' => $sy->id,
            'school_year_id' => $sy->id, 'is_active' => true,
        ]);
        $subject = Subject::create([
            'school_year_id' => $sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject 1',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => $type,
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $option->id, 'school_year_id' => $sy->id,
            'school_year' => $sy->name, 'subject_name' => $subject->name,
            'year_level_section' => 'G-8 X', 'teacher_id' => User::factory()->create()->id, 'status' => 'draft',
        ]);
    }

    private function q1WithStudents(ClassRecord $record): ClassRecordQuarter
    {
        $q1 = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 1, 'is_locked' => false]);
        foreach ([[101, 'A', true], [102, 'B', true], [103, 'C', true], [104, 'D', false]] as $i => [$sid, $name, $active]) {
            ClassRecordStudent::create([
                'class_record_quarter_id' => $q1->id, 'student_id' => $sid, 'family_name' => $name,
                'given_name' => 'X', 'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => $active,
            ]);
        }

        return $q1;
    }

    private function activeIds(ClassRecordQuarter $q): array
    {
        return ClassRecordStudent::where('class_record_quarter_id', $q->id)
            ->where('is_active', true)->orderBy('sequence_number')->pluck('student_id')->all();
    }

    public function test_a_new_quarter_inherits_the_active_students_of_the_previous_one(): void
    {
        $record = $this->makeRecord();
        $this->q1WithStudents($record);

        $this->actingAs($record->teacher ?? User::find($record->teacher_id))
            ->postJson(route('class-records.attendance.store-dates', ['classRecord' => $record->id, 'q' => 2]), ['date' => '2026-11-03'])
            ->assertOk();

        $q2 = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 2)->firstOrFail();
        $this->assertSame([101, 102, 103], $this->activeIds($q2));
    }

    public function test_a_quarter_that_already_has_rows_is_not_touched(): void
    {
        $record = $this->makeRecord();
        $this->q1WithStudents($record);
        $q2 = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 2, 'is_locked' => false]);
        ClassRecordStudent::create([
            'class_record_quarter_id' => $q2->id, 'student_id' => 999, 'family_name' => 'Z',
            'given_name' => 'Z', 'sex' => 'F', 'sequence_number' => 1, 'is_active' => false,
        ]);

        $this->assertSame(0, app(\App\Services\ClassRecord\QuarterRosterSeeder::class)->seedIfEmpty($record, $q2));
        $this->assertSame(1, ClassRecordStudent::where('class_record_quarter_id', $q2->id)->count());
    }

    public function test_past_school_year_records_are_not_seeded(): void
    {
        $record = $this->makeRecord(currentYear: false);
        $this->q1WithStudents($record);
        $q2 = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 2, 'is_locked' => false]);

        $this->assertSame(0, app(\App\Services\ClassRecord\QuarterRosterSeeder::class)->seedIfEmpty($record, $q2));
    }

    public function test_an_elective_is_seeded_too(): void
    {
        $record = $this->makeRecord(type: 'elective');
        $this->q1WithStudents($record);

        $q2 = app(\App\Services\ClassRecord\QuarterRosterSeeder::class)->resolve($record, 2);

        $this->assertSame([101, 102, 103], $this->activeIds($q2));
    }

    public function test_q3_falls_back_to_the_nearest_earlier_quarter_with_a_roster(): void
    {
        $record = $this->makeRecord();
        $this->q1WithStudents($record);
        ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 2, 'is_locked' => false]);

        $q3 = app(\App\Services\ClassRecord\QuarterRosterSeeder::class)->resolve($record, 3);

        $this->assertSame([101, 102, 103], $this->activeIds($q3));
    }

    public function test_backfill_command_dry_run_writes_nothing_and_apply_seeds_empty_quarters(): void
    {
        $record = $this->makeRecord();
        $this->q1WithStudents($record);
        $q2 = ClassRecordQuarter::create(['class_record_id' => $record->id, 'quarter' => 2, 'is_locked' => false]);

        $this->artisan('class-record:seed-quarter-rosters')->assertSuccessful();
        $this->assertSame([], $this->activeIds($q2));

        $this->artisan('class-record:seed-quarter-rosters', ['--apply' => true])->assertSuccessful();
        $this->assertSame([101, 102, 103], $this->activeIds($q2));
    }
}
