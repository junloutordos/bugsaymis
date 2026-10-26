<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\ResponseItem;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class StudentEvaluationTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private array $students = [];
    private Period $openPeriod;

    private function openPeriodWithStudents(int $count = 2): void
    {
        $section = $this->section();
        $this->students = $this->enroll($section, $count);
        $this->teach($this->teacher(), $this->subject(), $section);
        $svc = app(PeriodService::class);
        $this->openPeriod = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->openPeriod, $this->employee());
        foreach ($this->students as $studentId) {
            app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->acknowledge($studentId, $this->openPeriod);
        }
    }

    private function fullAnswers(int $score = 5): array
    {
        return Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
    }

    private function taskOf(int $studentId): Task
    {
        return Task::where('student_id', $studentId)->firstOrFail();
    }

    public function test_index_lists_only_the_signed_in_students_tasks(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('period.name', 'Sem 2')->has('tasks', 1)
                ->where('tasks.0.teacher', 'Mary Ann Ganzon')->where('tasks.0.status', 'pending'));
    }

    public function test_index_with_no_open_period_shows_an_empty_state_not_an_error(): void
    {
        $section = $this->section();
        [$student] = $this->enroll($section, 1);
        $this->loginAsStudent($student);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('period', null)->has('tasks', 0));
    }

    public function test_student_with_no_tasks_in_an_open_period_gets_an_empty_list(): void
    {
        $this->openPeriodWithStudents(1);
        $section = $this->section('Ruby');
        [$other] = $this->enroll($section, 1); // enrolled but nobody teaches Ruby
        $this->loginAsStudent($other);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->has('tasks', 0));
    }

    public function test_draft_autosave_merges_answers_and_marks_in_progress(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        [$a, $b] = Item::orderBy('id')->limit(2)->pluck('id')->all();

        $this->putJson(route('student-portal.teacher-evaluations.draft', $task), ['answers' => [$a => 4]])->assertOk();
        $this->putJson(route('student-portal.teacher-evaluations.draft', $task), ['answers' => [$b => 5], 'strengths' => 'Funny'])->assertOk();

        $task->refresh();
        $this->assertSame('in_progress', $task->status);
        $this->assertSame(4, $task->draft['answers'][$a]);
        $this->assertSame(5, $task->draft['answers'][$b]);
        $this->assertSame('Funny', $task->draft['strengths']);
    }

    public function test_score_outside_1_to_5_is_rejected(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $itemId = Item::value('id');

        $this->putJson(route('student-portal.teacher-evaluations.draft', $this->taskOf($this->students[0])), ['answers' => [$itemId => 6]])
            ->assertStatus(422);
    }

    public function test_submit_stores_an_anonymous_response_and_locks_the_task(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), [
            'answers' => $this->fullAnswers(5), 'strengths' => 'Explains well', 'suggestions' => '',
        ])->assertOk();

        $task->refresh();
        $this->assertSame('submitted', $task->status);
        $this->assertNull($task->draft);
        $this->assertSame(now()->toDateString(), $task->submitted_on->toDateString());

        $response = Response::firstOrFail();
        $this->assertSame($task->teacher_id, (int) $response->teacher_id);
        $this->assertSame('Explains well', $response->strengths);
        $this->assertNull($response->suggestions);
        $this->assertSame(21, ResponseItem::where('response_id', $response->id)->count());
        foreach (Schema::getColumnListing('teacher_eval_responses') as $col) {
            $this->assertNotEquals($this->students[0], $response->{$col} ?? null, "response.$col must not hold the student id");
        }
    }

    public function test_submit_requires_every_item(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $answers = $this->fullAnswers();
        unset($answers[Item::value('id')]);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->taskOf($this->students[0])), ['answers' => $answers])
            ->assertStatus(422);
        $this->assertSame(0, Response::count());
    }

    public function test_submitting_twice_creates_only_one_response(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        $payload = ['answers' => $this->fullAnswers()];

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), $payload)->assertOk();
        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), $payload)->assertStatus(409);

        $this->assertSame(1, Response::count());
    }

    public function test_submit_after_the_period_closes_is_forbidden(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        app(PeriodService::class)->close($this->openPeriod, $this->employee(), force: true);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->taskOf($this->students[0])), ['answers' => $this->fullAnswers()])
            ->assertForbidden();
        $this->assertSame(0, Response::count());
    }

    public function test_an_excused_task_cannot_be_submitted(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        $task->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), ['answers' => $this->fullAnswers()])->assertStatus(409);
    }

    public function test_a_student_cannot_touch_another_students_task(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $theirs = $this->taskOf($this->students[1]);

        $this->get(route('student-portal.teacher-evaluations.show', $theirs))->assertNotFound();
        $this->putJson(route('student-portal.teacher-evaluations.draft', $theirs), ['answers' => []])->assertNotFound();
        $this->postJson(route('student-portal.teacher-evaluations.submit', $theirs), ['answers' => $this->fullAnswers()])->assertNotFound();
    }

    public function test_dashboard_card_counts_pending_tasks(): void
    {
        $this->openPeriodWithStudents();
        $card = app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->dashboardCard($this->students[0]);

        $this->assertSame(['period' => 'Sem 2', 'pending' => 1, 'total' => 1], $card);
        $this->assertNull(app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->dashboardCard(999999999));
    }
}
