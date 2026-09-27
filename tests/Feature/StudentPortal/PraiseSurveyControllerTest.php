<?php

namespace Tests\Feature\StudentPortal;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyControllerTest extends TestCase
{
    use RefreshDatabase;

    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $this->studentId, 'pisaysystemID' => "PS{$this->studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);
        session(['student_pisaysystemID' => "PS{$this->studentId}"]);
    }

    private function pendingRoster(): array
    {
        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $criterion = $type->criteria()->create([
            'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        foreach (['Explains lessons clearly', 'Is well-prepared for class', 'Is approachable for questions', 'Gives fair assessments', 'Manages class time well'] as $i => $label) {
            PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => $label, 'audience' => 'student', 'sort_order' => $i + 1]);
        }
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $this->studentId]);

        return [$roster, $criterion, $nomination];
    }

    public function test_requires_a_student_portal_session(): void
    {
        session()->forget('student_pisaysystemID');

        $response = $this->get(route('student-portal.praise-surveys.index'));

        $response->assertRedirect(route('student-portal.login'));
    }

    public function test_index_lists_only_this_students_pending_surveys(): void
    {
        [$roster] = $this->pendingRoster();
        $otherStudentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $otherStudentId, 'pisaysystemID' => "PS{$otherStudentId}", 'firstname' => 'Other', 'lastname' => 'Student']);
        PraiseSurveyRoster::create(['nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'respondent_type' => 'student', 'student_id' => $otherStudentId]);

        $response = $this->get(route('student-portal.praise-surveys.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('surveys', 1)->where('surveys.0.id', $roster->id));
    }

    public function test_show_returns_the_correct_audience_questions(): void
    {
        [$roster, $criterion] = $this->pendingRoster();

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('questions', 5));
    }

    public function test_cannot_view_another_students_survey(): void
    {
        [$roster] = $this->pendingRoster();
        $otherStudentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $otherStudentId, 'pisaysystemID' => "PS{$otherStudentId}", 'firstname' => 'Other', 'lastname' => 'Student']);
        session(['student_pisaysystemID' => "PS{$otherStudentId}"]);

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertNotFound();
    }

    public function test_submit_records_a_response_and_removes_it_from_pending(): void
    {
        [$roster] = $this->pendingRoster();

        $response = $this->post(route('student-portal.praise-surveys.submit', $roster), [
            'item_scores' => [4, 5, 4, 5, 4],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_criterion_scores', [
            'nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'rater_student_id' => $this->studentId,
        ]);

        $index = $this->get(route('student-portal.praise-surveys.index'));
        $index->assertInertia(fn ($page) => $page->has('surveys', 0));
    }

    public function test_cannot_submit_twice(): void
    {
        [$roster] = $this->pendingRoster();
        $this->post(route('student-portal.praise-surveys.submit', $roster), ['item_scores' => [4, 4, 4, 4, 4]]);

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertNotFound();
    }
}
