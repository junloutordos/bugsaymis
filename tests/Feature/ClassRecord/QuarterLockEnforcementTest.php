<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordAssessmentDeletionRequest;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterLockEnforcementTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function lockedWorld(): array
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);

        return [$teacher, $record, $quarter];
    }

    public function test_every_quarter_write_route_refuses_a_locked_quarter(): void
    {
        [$teacher, $record, $quarter] = $this->lockedWorld();
        $studentId = DB::table('students')->insertGetId([
            'pisaysystemID' => 'PS'.str_pad((string) mt_rand(1, 999999999), 9, '0', STR_PAD_LEFT),
            'lastname' => 'Cruz', 'firstname' => 'Juan', 'sex' => 'M',
        ]);
        $crStudent = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $studentId,
            'family_name' => 'Cruz', 'given_name' => 'Juan', 'sequence_number' => 1, 'is_active' => true,
        ]);
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Quiz 1', 'max_score' => 10, 'sort_order' => 1,
        ]);
        $date = ClassRecordAttendanceDate::create([
            'class_record_quarter_id' => $quarter->id, 'subject_id' => $record->subject_id, 'date' => '2025-09-01', 'sort_order' => 1,
        ]);
        $quarter->update(['is_locked' => true, 'locked_at' => now()]);

        $routes = [
            ['post', route('class-records.scores.upsert', [$record->id, 1]), ['scores' => [['student_id' => $crStudent->id, 'assessment_id' => $assessment->id, 'score' => 5]]]],
            ['post', route('class-records.assessments.upsert', [$record->id, 1]), ['assessments' => []]],
            ['post', route('class-records.assessments.plot', [$record->id, 1]), ['grading_category_id' => $this->category->id, 'title' => 'New', 'activity_date' => '2025-09-02', 'max_score' => 10]],
            ['post', route('class-records.students.upsert', [$record->id, 1]), ['students' => []]],
            ['post', route('class-records.students.import', [$record->id, 1]), ['rows' => []]],
            ['post', route('class-records.attendance.store-dates', [$record->id, 1]), ['date' => '2025-09-03']],
            ['post', route('class-records.attendance.upsert', [$record->id, 1]), ['records' => [['date_id' => $date->id, 'student_id' => $crStudent->id, 'status' => 'present']]]],
            ['post', route('class-records.ila.store-date', [$record->id, 1]), ['date' => '2025-09-04']],
            ['put', route('class-records.quarters.grading-option', [$record->id, 1]), ['grading_option_id' => $this->option->id]],
        ];

        foreach ($routes as [$verb, $url, $payload]) {
            $res = $this->actingAs($teacher)->{$verb.'Json'}($url, $payload);
            $this->assertContains($res->getStatusCode(), [403, 422], "$verb $url returned {$res->getStatusCode()} on a locked quarter: ".$res->getContent());
            $this->assertStringContainsStringIgnoringCase('lock', (string) $res->getContent(), "$verb $url did not mention the lock: ".$res->getContent());
        }
    }

    public function test_approved_deletion_request_cannot_delete_from_a_locked_quarter(): void
    {
        [$teacher, $record, $quarter] = $this->lockedWorld();
        $acidaa = $this->makeAcidaa();
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Quiz 1', 'max_score' => 10, 'sort_order' => 1,
        ]);
        $req = ClassRecordAssessmentDeletionRequest::create([
            'class_record_assessment_id' => $assessment->id, 'class_record_quarter_id' => $quarter->id,
            'title' => 'Quiz 1', 'assessment_number' => 1, 'activity_date' => '2025-09-01', 'max_score' => 10, 'requested_by_id' => $teacher->id, 'reason' => 'x', 'status' => 'pending',
        ]);
        $quarter->update(['is_locked' => true, 'locked_at' => now()]);

        $this->actingAs($acidaa)
            ->postJson(route('approvals.approve', ['type' => 'assessment_deletion_requests', 'id' => $req->id]))
            ->assertStatus(422);

        $this->assertNotNull(ClassRecordAssessment::find($assessment->id));
    }

    public function test_record_meta_edit_no_longer_depends_on_record_level_status(): void
    {
        [$teacher, $record] = $this->lockedWorld();
        $record->update(['status' => 'submitted']);

        // Editing a record's label while only ONE quarter is in review must still be allowed.
        $this->actingAs($teacher)->putJson(route('class-records.update', $record->id), ['category_label' => 'Ongoing'])->assertOk();
    }
}
