<?php

namespace Tests\Feature\ClassRecord;

use App\Console\Commands\ClassRecord\GenerateIlaDates;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassRecordIlaTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private GradingOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2026-01-15', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
    }

    private function makeSection(): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function makeSubject(bool $hasIlp = true): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject 1',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
            'has_ilp' => $hasIlp,
        ]);
    }

    private function makeRecord(User $teacher, Section $section, Subject $subject): ClassRecord
    {
        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
    }

    private function makeQuarter(ClassRecord $record, int $q = 1, bool $locked = false): ClassRecordQuarter
    {
        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id,
            'quarter' => $q, 'is_locked' => $locked,
        ]);
    }

    private function makeIlpSchedule(User $teacher, Section $section, Subject $subject, string $day): ClassSchedule
    {
        return ClassSchedule::create([
            'user_id' => $teacher->id, 'subject_id' => $subject->id, 'section_id' => $section->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'entry_type' => 'class', 'session_type' => 'ilp', 'day_of_week' => $day,
            'start_time' => '15:30', 'end_time' => '16:00', 'status' => 'active',
        ]);
    }

    // ── GenerateIlaDates command ───────────────────────────────────────────────

    public function test_command_creates_an_auto_generated_ila_date_for_a_matching_schedule(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $quarter = $this->makeQuarter($record);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03']) // a Monday
            ->assertSuccessful();

        $this->assertDatabaseHas('class_record_ila_dates', [
            'class_record_quarter_id' => $quarter->id,
            'date' => '2026-08-03',
            'is_auto_generated' => true,
        ]);
    }

    public function test_command_skips_subjects_without_has_ilp(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject(hasIlp: false);
        $record = $this->makeRecord($teacher, $section, $subject);
        $this->makeQuarter($record);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_command_skips_when_no_class_record_exists_yet(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_command_skips_when_quarter_is_ambiguous(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $this->makeQuarter($record, 1, locked: false);
        $this->makeQuarter($record, 2, locked: false); // two unlocked quarters — ambiguous
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_command_skips_archived_class_records(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $record->update(['status' => 'archived']);
        $this->makeQuarter($record);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_command_does_not_fire_on_a_non_scheduled_day(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $this->makeQuarter($record);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Friday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03']) // a Monday
            ->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    // ── Quarter calendar resolution ────────────────────────────────────────────

    private function setCalendar(array $rows): void
    {
        foreach ($rows as $q => [$start, $end]) {
            \App\Models\ClassRecord\SchoolYearQuarter::create([
                'school_year_id' => $this->sy->id, 'quarter' => $q, 'start_date' => $start, 'end_date' => $end,
            ]);
        }
    }

    private function recordWithMonday(): array
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        return $record->id ? [$record] : [];
    }

    public function test_calendar_routes_dates_to_the_quarter_they_fall_in_even_with_two_unlocked_quarters(): void
    {
        [$record] = $this->recordWithMonday();
        $q1 = $this->makeQuarter($record, 1);
        $q2 = $this->makeQuarter($record, 2); // both unlocked — used to be skipped as ambiguous
        $this->setCalendar([1 => [null, '2026-09-30'], 2 => ['2026-10-05', '2026-12-18']]);

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-09-28'])->assertSuccessful(); // Monday
        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-10-05'])->assertSuccessful(); // Monday

        $this->assertDatabaseHas('class_record_ila_dates', ['class_record_quarter_id' => $q1->id, 'date' => '2026-09-28']);
        $this->assertDatabaseHas('class_record_ila_dates', ['class_record_quarter_id' => $q2->id, 'date' => '2026-10-05']);
        $this->assertDatabaseMissing('class_record_ila_dates', ['class_record_quarter_id' => $q1->id, 'date' => '2026-10-05']);
    }

    public function test_calendar_creates_the_target_quarter_row_when_missing(): void
    {
        [$record] = $this->recordWithMonday();
        $this->makeQuarter($record, 1);
        $this->setCalendar([1 => [null, '2026-09-30'], 2 => ['2026-10-05', null]]);

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-10-05'])->assertSuccessful();

        $q2 = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 2)->first();
        $this->assertNotNull($q2);
        $this->assertDatabaseHas('class_record_ila_dates', ['class_record_quarter_id' => $q2->id, 'date' => '2026-10-05']);
    }

    public function test_calendar_skips_dates_in_a_gap_between_quarters(): void
    {
        [$record] = $this->recordWithMonday();
        $this->makeQuarter($record, 1);
        $this->setCalendar([1 => [null, '2026-09-30'], 2 => ['2026-10-12', null]]);

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-10-05'])->assertSuccessful(); // break week

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_calendar_skips_when_target_quarter_is_locked(): void
    {
        [$record] = $this->recordWithMonday();
        $this->makeQuarter($record, 2, locked: true);
        $this->setCalendar([2 => ['2026-10-05', null]]);

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-10-05'])->assertSuccessful();

        $this->assertDatabaseCount('class_record_ila_dates', 0);
    }

    public function test_calendar_resolves_all_four_quarters(): void
    {
        [$record] = $this->recordWithMonday();
        $this->setCalendar([
            1 => ['2026-08-03', '2026-09-30'], 2 => ['2026-10-05', '2026-12-18'],
            3 => ['2027-01-04', '2027-03-12'], 4 => ['2027-03-15', '2027-05-28'],
        ]);

        foreach ([['2026-08-10', 1], ['2026-10-12', 2], ['2027-01-11', 3], ['2027-03-22', 4]] as [$date, $q]) {
            $this->artisan(GenerateIlaDates::class, ['--date' => $date])->assertSuccessful();
            $quarter = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $q)->firstOrFail();
            $this->assertDatabaseHas('class_record_ila_dates', ['class_record_quarter_id' => $quarter->id, 'date' => $date]);
        }
    }

    public function test_fix_command_moves_untouched_auto_dates_and_skips_teacher_edited_ones(): void
    {
        [$record] = $this->recordWithMonday();
        $q1 = $this->makeQuarter($record, 1);
        $q2 = $this->makeQuarter($record, 2);
        $this->setCalendar([1 => [null, '2026-09-30'], 2 => ['2026-10-05', null]]);
        $untouched = ClassRecordIlaDate::create(['class_record_quarter_id' => $q1->id, 'date' => '2026-10-05', 'sort_order' => 1, 'is_auto_generated' => true]);
        $edited = ClassRecordIlaDate::create(['class_record_quarter_id' => $q1->id, 'date' => '2026-10-12', 'sort_order' => 2, 'is_auto_generated' => true, 'title' => 'Lab work']);
        $correct = ClassRecordIlaDate::create(['class_record_quarter_id' => $q1->id, 'date' => '2026-09-28', 'sort_order' => 3, 'is_auto_generated' => true]);

        $this->artisan('class-record:fix-ila-quarters')->assertSuccessful(); // dry run
        $this->assertEquals($q1->id, $untouched->fresh()->class_record_quarter_id);

        $this->artisan('class-record:fix-ila-quarters', ['--commit' => true])->assertSuccessful();

        $this->assertEquals($q2->id, $untouched->fresh()->class_record_quarter_id);
        $this->assertEquals($q1->id, $edited->fresh()->class_record_quarter_id);
        $this->assertEquals($q1->id, $correct->fresh()->class_record_quarter_id);
    }

    public function test_only_admins_can_set_the_quarter_calendar(): void
    {
        $payload = ['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-05'];

        $this->actingAs(User::factory()->create())
            ->putJson(route('school-year-quarters.upsert'), $payload)->assertForbidden();

        $permission = \App\Models\Permission::firstOrCreate(['name' => 'class-records.admin'], ['module' => 'Class Records', 'description' => 'Admin']);
        $role = \App\Models\Role::create(['name' => 'CRAdmin_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $admin = User::factory()->create();
        $admin->roles()->attach($role->id);

        $this->actingAs($admin->fresh())->putJson(route('school-year-quarters.upsert'), $payload)->assertOk();
        $this->assertDatabaseHas('school_year_quarters', ['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-05']);

        $this->actingAs($admin->fresh())
            ->putJson(route('school-year-quarters.upsert'), ['school_year_id' => $this->sy->id, 'quarter' => 3])
            ->assertStatus(422); // needs at least one date
    }

    // ── Controller endpoints ───────────────────────────────────────────────────

    public function test_teacher_can_mark_and_save_ila_status(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);
        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Doe', 'given_name' => 'Jane',
            'sequence_number' => 1, 'is_active' => true,
        ]);

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'records' => [['date_id' => $date->id, 'student_id' => $student->id, 'status' => 'compliant']],
            ])
            ->assertOk();

        $this->assertDatabaseHas('class_record_ila_records', [
            'class_record_ila_date_id' => $date->id,
            'class_record_student_id' => $student->id,
            'status' => 'compliant',
        ]);
    }

    public function test_upsert_rejects_a_date_belonging_to_another_class_record(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Doe', 'given_name' => 'Jane',
            'sequence_number' => 1, 'is_active' => true,
        ]);

        // A date belonging to a DIFFERENT class record's quarter.
        $otherRecord = $this->makeRecord(User::factory()->create(), $this->makeSection(), $this->makeSubject());
        $otherQuarter = $this->makeQuarter($otherRecord);
        $foreignDate = ClassRecordIlaDate::create(['class_record_quarter_id' => $otherQuarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'records' => [['date_id' => $foreignDate->id, 'student_id' => $student->id, 'status' => 'compliant']],
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'One or more dates do not belong to this quarter.']);

        $this->assertDatabaseMissing('class_record_ila_records', ['class_record_ila_date_id' => $foreignDate->id]);
    }

    public function test_upsert_rejects_a_student_belonging_to_another_class_record(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        // A student belonging to a DIFFERENT class record's quarter.
        $otherRecord = $this->makeRecord(User::factory()->create(), $this->makeSection(), $this->makeSubject());
        $otherQuarter = $this->makeQuarter($otherRecord);
        $foreignStudent = ClassRecordStudent::create([
            'class_record_quarter_id' => $otherQuarter->id, 'family_name' => 'Roe', 'given_name' => 'Richard',
            'sequence_number' => 1, 'is_active' => true,
        ]);

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'records' => [['date_id' => $date->id, 'student_id' => $foreignStudent->id, 'status' => 'compliant']],
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'One or more students do not belong to this class record.']);

        $this->assertDatabaseMissing('class_record_ila_records', ['class_record_student_id' => $foreignStudent->id]);
    }

    public function test_locked_quarter_blocks_ila_changes(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record, 1, locked: true);

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', ['classRecord' => $record->id, 'q' => 1]), [
                'date' => '2026-08-03',
            ])
            ->assertStatus(403);
    }

    public function test_non_owner_cannot_view_ila(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $record = $this->makeRecord($owner, $this->makeSection(), $this->makeSubject());
        $this->makeQuarter($record);

        $this->actingAs($stranger)
            ->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))
            ->assertForbidden();
    }

    // ── Activity title (updateTitle) ─────────────────────────────────────────

    public function test_teacher_can_set_the_activity_title_on_a_non_graded_date(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        $this->actingAs($teacher)
            ->patchJson(route('class-records.ila.update-title', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]), [
                'title' => 'Reading Comprehension Worksheet',
            ])
            ->assertOk()
            ->assertJsonFragment(['title' => 'Reading Comprehension Worksheet']);

        $this->assertDatabaseHas('class_record_ila_dates', [
            'id' => $date->id, 'title' => 'Reading Comprehension Worksheet',
        ]);
    }

    public function test_title_update_is_blocked_once_the_date_is_graded(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create([
            'class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1, 'is_graded' => true,
        ]);

        $this->actingAs($teacher)
            ->patchJson(route('class-records.ila.update-title', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]), [
                'title' => 'New Title',
            ])
            ->assertStatus(422);
    }

    public function test_title_update_is_blocked_for_a_locked_quarter(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record, 1, locked: true);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        $this->actingAs($teacher)
            ->patchJson(route('class-records.ila.update-title', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]), [
                'title' => 'New Title',
            ])
            ->assertStatus(403);
    }

    public function test_non_owner_cannot_set_the_activity_title(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $record = $this->makeRecord($owner, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        $this->actingAs($stranger)
            ->patchJson(route('class-records.ila.update-title', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]), [
                'title' => 'New Title',
            ])
            ->assertForbidden();
    }

    public function test_ila_endpoints_are_blocked_for_a_subject_without_ilp(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject(hasIlp: false));
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1]);

        $this->actingAs($teacher)
            ->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))
            ->assertForbidden();

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', ['classRecord' => $record->id, 'q' => 1]), ['date' => '2026-08-04'])
            ->assertForbidden();

        $this->actingAs($teacher)
            ->deleteJson(route('class-records.ila.destroy-date', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]))
            ->assertForbidden();

        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.upsert', ['classRecord' => $record->id, 'q' => 1]), ['records' => []])
            ->assertForbidden();
    }

    // ── Delete → recreate must not resurrect old data ──────────────────────────

    public function test_recreating_a_deleted_date_defaults_to_compliant_and_does_not_bring_back_old_marks(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $student = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Doe', 'given_name' => 'Jane',
            'sequence_number' => 1, 'is_active' => true,
        ]);
        $params = ['classRecord' => $record->id, 'q' => 1];

        $first = $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', $params), ['date' => '2026-08-03'])
            ->assertOk()->json('id');
        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.upsert', $params), [
                'records' => [['date_id' => $first, 'student_id' => $student->id, 'status' => 'non_compliant']],
            ])->assertOk();

        $this->actingAs($teacher)
            ->deleteJson(route('class-records.ila.destroy-date', $params + ['ilaDate' => $first]))
            ->assertOk();

        $second = $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', $params), ['date' => '2026-08-03'])
            ->assertOk()->json('id');

        // Fresh Compliant default — the old non_compliant mark is gone.
        $this->assertDatabaseCount('class_record_ila_records', 1);
        $this->assertDatabaseHas('class_record_ila_records', [
            'class_record_ila_date_id' => $second, 'class_record_student_id' => $student->id, 'status' => 'compliant',
        ]);
        $this->actingAs($teacher)
            ->getJson(route('class-records.ila.index', $params))
            ->assertOk()
            ->assertJsonPath("records.{$student->id}_{$second}", 'compliant')
            ->assertJsonPath('dates.0.id', $second);
    }

    // ── Default Compliant: manual dates + read-time gap fill ───────────────────

    private function makeStudent(ClassRecordQuarter $quarter, string $name, bool $active = true): ClassRecordStudent
    {
        return ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => $name, 'given_name' => 'X',
            'sequence_number' => 1, 'is_active' => $active,
        ]);
    }

    public function test_a_manually_added_date_defaults_every_active_student_to_compliant(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $a = $this->makeStudent($quarter, 'Aa');
        $inactive = $this->makeStudent($quarter, 'Zz', active: false);

        $id = $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', ['classRecord' => $record->id, 'q' => 1]), ['date' => '2026-08-04'])
            ->assertOk()->json('id');

        $this->assertDatabaseHas('class_record_ila_records', ['class_record_ila_date_id' => $id, 'class_record_student_id' => $a->id, 'status' => 'compliant']);
        $this->assertDatabaseMissing('class_record_ila_records', ['class_record_student_id' => $inactive->id]);
    }

    public function test_reading_the_grid_fills_blanks_for_late_students_without_overwriting_marks(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1, 'is_auto_generated' => true]);
        $early = $this->makeStudent($quarter, 'Early');
        $date->records()->create(['class_record_student_id' => $early->id, 'status' => 'non_compliant']);
        $late = $this->makeStudent($quarter, 'Late');   // joined after the date was generated

        $this->actingAs($teacher)
            ->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))
            ->assertOk()
            ->assertJsonPath("records.{$late->id}_{$date->id}", 'compliant')
            ->assertJsonPath("records.{$early->id}_{$date->id}", 'non_compliant');
    }

    public function test_reading_the_grid_skips_graded_dates_locked_quarters_and_past_school_years(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $graded = ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1, 'is_graded' => true]);
        $this->makeStudent($quarter, 'Aa');

        $this->actingAs($teacher)->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))->assertOk();
        $this->assertDatabaseCount('class_record_ila_records', 0);          // graded date untouched

        $quarter->update(['is_locked' => true, 'locked_at' => now()]);
        $graded->update(['is_graded' => false]);
        $this->actingAs($teacher)->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))->assertOk();
        $this->assertDatabaseCount('class_record_ila_records', 0);          // locked quarter untouched

        $quarter->update(['is_locked' => false]);
        $this->sy->update(['is_current' => false]);
        $this->actingAs($teacher)->getJson(route('class-records.ila.index', ['classRecord' => $record->id, 'q' => 1]))->assertOk();
        $this->assertDatabaseCount('class_record_ila_records', 0);          // past school year untouched
    }

    public function test_deleting_a_graded_date_is_blocked(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $date = ClassRecordIlaDate::create([
            'class_record_quarter_id' => $quarter->id, 'date' => '2026-08-03', 'sort_order' => 1, 'is_graded' => true,
        ]);

        $this->actingAs($teacher)
            ->deleteJson(route('class-records.ila.destroy-date', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]))
            ->assertStatus(422);

        $this->assertDatabaseHas('class_record_ila_dates', ['id' => $date->id]);
    }

    public function test_command_does_not_recreate_an_auto_date_the_teacher_removed(): void
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $subject = $this->makeSubject();
        $record = $this->makeRecord($teacher, $section, $subject);
        $quarter = $this->makeQuarter($record);
        $this->makeIlpSchedule($teacher, $section, $subject, 'Monday');

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();
        $date = ClassRecordIlaDate::where('class_record_quarter_id', $quarter->id)->firstOrFail();

        $this->actingAs($teacher)
            ->deleteJson(route('class-records.ila.destroy-date', ['classRecord' => $record->id, 'q' => 1, 'ilaDate' => $date->id]))
            ->assertOk();

        $this->artisan(GenerateIlaDates::class, ['--date' => '2026-08-03'])->assertSuccessful();
        $this->assertDatabaseCount('class_record_ila_dates', 0);

        // Explicitly re-adding lifts the tombstone.
        $this->actingAs($teacher)
            ->postJson(route('class-records.ila.store-date', ['classRecord' => $record->id, 'q' => 1]), ['date' => '2026-08-03'])
            ->assertOk();
        $this->assertDatabaseCount('class_record_ila_dates', 1);
        $this->assertDatabaseCount('class_record_ila_removed_dates', 0);
    }

    // ── Printed report lists the activities (SWR-2026-0020) ────────────────────

    public function test_pdf_view_lists_activity_titles_and_dates_under_the_matrix(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher, $this->makeSection(), $this->makeSubject());
        $quarter = $this->makeQuarter($record);
        $this->makeStudent($quarter, 'Aa');

        ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-04', 'sort_order' => 1, 'title' => 'Reading Comprehension Worksheet']);
        ClassRecordIlaDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-11', 'sort_order' => 2]);

        $data = app(\App\Services\ClassRecord\ClassRecordIlaPdfService::class)->buildPrintData($quarter);

        $this->assertSame(
            ['Reading Comprehension Worksheet', 'Independent Learning Activity'],
            $data['activities']->pluck('title')->all(),
        );

        $html = view('class-record.ila-pdf', array_merge(['classRecord' => $record, 'qLabel' => 'First'], $data))->render();

        $this->assertStringContainsString('Activity Details', $html);
        $this->assertStringContainsString('Aug 4, 2026', $html);
        $this->assertStringContainsString('Reading Comprehension Worksheet', $html);
    }
}
