<?php

namespace Tests\Feature\ClassRecord;

use App\Models\AuditLog;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * The Homeroom Coordinator of a section (resolved as the WAT does) reads every tab of its class records
 * and writes ONLY the Setup tab — including past the Wednesday plotting deadline. Scores, attendance,
 * roster and quarter locking stay with the teacher.
 */
class ClassRecordCoordinatorSetupTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function world(): array
    {
        $teacher = User::factory()->create();
        $section = $this->makeSection();
        $record = $this->makeRecord($teacher, $section);
        $this->makeQuarter($record, 1);

        return [$teacher, $section, $record, $this->makeGradeCoordinator()];
    }

    private function plotPayload(string $date, string $title = 'Coordinator Quiz'): array
    {
        return [
            'grading_category_id' => $this->category->id, 'title' => $title, 'is_graded' => true,
            'activity_date' => $date, 'activity_dates' => [$date], 'max_score' => 20,
        ];
    }

    public function test_coordinator_opens_the_record_read_only_with_setup_editable(): void
    {
        [, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)->get(route('class-records.page.show', $record))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isMonitorView', true)->where('canEditSetup', true));
    }

    public function test_coordinator_sees_the_record_in_the_list_but_not_other_sections(): void
    {
        [, , $record, $coordinator] = $this->world();
        // Grade 9 is outside the COORD-HRG7&8 range.
        $grade9 = $this->makeSection();
        $grade9->update(['levelid' => 9]);
        $other = $this->makeRecord(User::factory()->create(), $grade9);

        $this->actingAs($coordinator)->get(route('class-records.page.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isCoordinator', true)
                ->where('classRecords.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$record->id]));
        $this->assertNotNull($other);
    }

    public function test_coordinator_of_another_section_is_refused(): void
    {
        [, , $record] = $this->world();
        $stranger = $this->makeCoordinator($this->makeSection()); // another section's adviser

        $this->actingAs($stranger)->get(route('class-records.page.show', $record))->assertForbidden();
        $this->actingAs($stranger)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload('2027-02-01'))
            ->assertForbidden();
    }

    public function test_coordinator_can_plot_setup_and_the_teacher_is_told_and_it_is_audited(): void
    {
        [$teacher, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload('2027-02-01'))
            ->assertCreated();

        $this->assertDatabaseHas('class_record_assessments', ['title' => 'Coordinator Quiz']);
        $this->assertTrue(AuditLog::where('action', 'class_record.setup_coordinator_edit')->where('user_id', $coordinator->id)->exists());
        $this->assertSame(1, $teacher->notifications()->count());
    }

    public function test_coordinator_can_plot_past_the_deadline_but_the_teacher_cannot(): void
    {
        [$teacher, , $record, $coordinator] = $this->world();
        $sameWeek = now()->toDateString();

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload($sameWeek, 'Teacher Late'))
            ->assertStatus(422);

        $this->actingAs($coordinator)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload($sameWeek, 'Coordinator Late'))
            ->assertCreated();
    }

    public function test_coordinator_can_save_setup_through_upsert(): void
    {
        [, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id, 'assessment_number' => 1, 'title' => 'FA1',
                    'is_graded' => true, 'activity_date' => '2027-02-02', 'max_score' => 10,
                ]],
            ])
            ->assertOk();

        $this->assertSame(1, ClassRecordAssessment::where('title', 'FA1')->count());
    }

    public function test_coordinator_cannot_write_scores_attendance_or_lock_the_quarter(): void
    {
        [, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)
            ->postJson(route('class-records.scores.upsert', ['classRecord' => $record->id, 'q' => 1]), ['scores' => []])
            ->assertForbidden();
        $this->actingAs($coordinator)
            ->postJson(route('class-records.attendance.store-dates', ['classRecord' => $record->id, 'q' => 1]), ['date' => '2027-02-02'])
            ->assertForbidden();
        $this->actingAs($coordinator)
            ->postJson(route('class-records.quarters.unlock', ['classRecord' => $record->id, 'q' => 1]))
            ->assertForbidden();
        $this->actingAs($coordinator)
            ->postJson(route('class-records.students.upsert', ['classRecord' => $record->id, 'q' => 1]), ['students' => []])
            ->assertForbidden();
    }

    public function test_coordinator_reads_scores_and_grades(): void
    {
        [, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)->getJson(route('class-records.scores.index', ['classRecord' => $record->id, 'q' => 1]))->assertOk();
        $this->actingAs($coordinator)->getJson(route('class-records.quarters.grades', ['classRecord' => $record->id, 'q' => 1]))->assertOk();
    }

    public function test_coordinator_cannot_apply_setup_to_other_sections_or_copy_from_a_record(): void
    {
        [, , $record, $coordinator] = $this->world();

        $this->actingAs($coordinator)
            ->postJson(route('class-records.assessments.apply-to-sections', ['classRecord' => $record->id, 'q' => 1]), ['target_ids' => []])
            ->assertForbidden();
        $this->actingAs($coordinator)
            ->postJson(route('class-records.assessments.copy-from-record', ['classRecord' => $record->id, 'q' => 1]), ['source_record_id' => $record->id])
            ->assertForbidden();
    }

    public function test_the_teacher_keeps_the_deadline_and_the_teacher_alone_is_unaffected(): void
    {
        [$teacher, , $record] = $this->world();

        $this->actingAs($teacher)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload('2027-02-01', 'Teacher Quiz'))
            ->assertCreated();
        $this->assertSame(0, AuditLog::where('action', 'class_record.setup_coordinator_edit')->count());
    }

    public function test_the_sections_own_adviser_reads_everything_but_cannot_write_setup(): void
    {
        [, $section, $record] = $this->world();
        $adviser = $this->makeCoordinator($section);

        $this->actingAs($adviser)->get(route('class-records.page.show', $record))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isMonitorView', true)->where('canEditSetup', false));
        $this->actingAs($adviser)->getJson(route('class-records.scores.index', ['classRecord' => $record->id, 'q' => 1]))->assertOk();

        $this->actingAs($adviser)
            ->postJson(route('class-records.assessments.plot', ['classRecord' => $record->id, 'q' => 1]), $this->plotPayload('2027-02-01'))
            ->assertForbidden();
        $this->actingAs($adviser)
            ->postJson(route('class-records.assessments.upsert', ['classRecord' => $record->id, 'q' => 1]), [
                'assessments' => [[
                    'grading_category_id' => $this->category->id, 'assessment_number' => 1, 'title' => 'FA1',
                    'is_graded' => true, 'activity_date' => '2027-02-02', 'max_score' => 10,
                ]],
            ])
            ->assertForbidden();
        $this->actingAs($adviser)
            ->putJson(route('class-records.quarters.grading-option', ['classRecord' => $record->id, 'q' => 1]), ['grading_option_id' => $this->option->id])
            ->assertForbidden();
    }

    public function test_coordinator_cannot_change_graded_or_max_score_of_a_scored_assessment(): void
    {
        [$teacher, , $record, $coordinator] = $this->world();
        $quarter = $record->quarters()->first();
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_number' => 1, 'title' => 'FA1', 'assessment_type' => 'formative',
            'is_graded' => true, 'is_major' => false, 'max_score' => 20, 'sort_order' => 1,
            'activity_date' => '2027-02-02',
        ]);
        $student = \App\Models\ClassRecord\ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'sequence_number' => 1, 'family_name' => 'Doe', 'given_name' => 'Jane', 'sex' => 'F', 'is_active' => true,
        ]);
        \App\Models\ClassRecord\ClassRecordScore::create([
            'class_record_assessment_id' => $assessment->id, 'class_record_student_id' => $student->id, 'score' => 15,
        ]);
        $payload = fn (array $over) => ['assessments' => [array_merge([
            'id' => $assessment->id, 'grading_category_id' => $this->category->id, 'assessment_number' => 1,
            'title' => 'FA1', 'is_graded' => true, 'activity_date' => '2027-02-02', 'max_score' => 20,
        ], $over)], 'confirm_non_graded_score_removal' => true];
        $url = route('class-records.assessments.upsert', ['classRecord' => $record->id, 'q' => 1]);

        $this->actingAs($coordinator)->postJson($url, $payload(['is_graded' => false]))->assertForbidden();
        $this->actingAs($coordinator)->postJson($url, $payload(['max_score' => 50]))->assertForbidden();
        $this->assertDatabaseHas('class_record_scores', ['class_record_assessment_id' => $assessment->id, 'score' => 15]);

        // A title-only fix is still allowed, and audited.
        $this->actingAs($coordinator)->postJson($url, $payload(['title' => 'FA1 revised', 'confirm_non_graded_score_removal' => null]))->assertOk();
        $this->assertTrue(AuditLog::where('action', 'class_record.setup_coordinator_edit')->where('new_values', 'like', '%1 edited%')->exists());

        // The teacher can still do it (with the existing confirmation).
        $this->actingAs($teacher)->postJson($url, $payload(['is_graded' => false, 'max_score' => 0, 'title' => 'FA1 revised']))->assertOk();
    }
}
