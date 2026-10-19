<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordScoreStaleDraftTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_deleted_assessment_in_the_batch_is_skipped_not_fatal(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);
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

        $response = $this->actingAs($teacher)->postJson(
            route('class-records.scores.upsert', [$record->id, 1]),
            ['scores' => [
                ['student_id' => $crStudent->id, 'assessment_id' => $assessment->id, 'score' => 7],
                ['student_id' => $crStudent->id, 'assessment_id' => 999999, 'score' => 3],
            ]]
        );

        $response->assertOk()->assertJsonCount(1, 'skipped');
        $this->assertDatabaseHas('class_record_scores', [
            'class_record_student_id' => $crStudent->id,
            'class_record_assessment_id' => $assessment->id,
            'score' => 7,
        ]);
        $this->assertDatabaseCount('class_record_scores', 1);
    }
}
