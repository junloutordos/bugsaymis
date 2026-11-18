<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\LateGrant;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\LateGrantService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/**
 * A student who missed a finalized period can be given a short window to finish; the period stays finalized for
 * everyone else and only the affected teacher's result is refreshed.
 */
class LateGrantTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private array $students = [];
    private Period $period;

    /** Two students; the first submits (score 5), then the period is closed and finalized with the second still pending. */
    private function finalizedWithOneMissing(): void
    {
        $section = $this->section();
        $this->students = $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 1']);
        $svc->open($this->period, $this->employee());
        $eval = app(StudentEvaluationService::class);
        foreach ($this->students as $id) {
            $eval->acknowledge($id, $this->period);
        }
        $eval->submit(Task::where('student_id', $this->students[0])->firstOrFail(), $this->answers(5), 'Great', null);
        $svc->close($this->period, $this->employee(), true);
        $svc->finalize($this->period->fresh(), $this->employee());
        $this->period = $this->period->fresh();
    }

    private function answers(int $score): array
    {
        return Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
    }

    private function lateTask(): Task
    {
        return Task::where('student_id', $this->students[1])->firstOrFail();
    }

    private function grant(int $days = 3): LateGrant
    {
        return app(LateGrantService::class)->grant($this->period, $this->students[1], 'CID approved', $days, $this->employee());
    }

    public function test_without_a_grant_a_finalized_period_refuses_the_student(): void
    {
        $this->finalizedWithOneMissing();

        $this->loginAsStudent($this->students[1]);
        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->where('period', null)->has('tasks', 0));
        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->lateTask()), ['answers' => $this->answers(3)])->assertStatus(403);
    }

    public function test_a_grant_lets_that_student_finish_and_refreshes_only_that_result(): void
    {
        $this->finalizedWithOneMissing();
        $before = Result::where('period_id', $this->period->id)->firstOrFail();
        $this->assertSame(1, $before->respondent_count);
        $before->update(['remarks_status' => 'approved', 'remarks_positive' => 'Old remark']);
        $this->grant();

        $this->loginAsStudent($this->students[1]);
        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->where('period.name', 'Sem 1')->has('tasks', 1));
        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->lateTask()), ['answers' => $this->answers(3)])->assertOk();

        $after = Result::where('period_id', $this->period->id)->firstOrFail();
        $this->assertSame(2, $after->respondent_count);
        $this->assertEqualsWithDelta(4.0, $after->gwa, 0.01);          // (5 + 3) / 2
        $this->assertSame('draft', $after->remarks_status);             // old remarks must be re-read
        $this->assertSame('Old remark', $after->remarks_positive);
        $this->assertSame('finalized', $this->period->fresh()->status);
        $this->assertSame('submitted', $this->lateTask()->status);
    }

    public function test_the_window_covers_only_the_granted_student(): void
    {
        $this->finalizedWithOneMissing();
        $this->grant();

        $this->loginAsStudent($this->students[0]);   // already submitted, never granted
        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->where('period', null));
    }

    public function test_an_expired_or_revoked_window_stops_working(): void
    {
        $this->finalizedWithOneMissing();
        $grant = $this->grant();
        $this->loginAsStudent($this->students[1]);

        $grant->update(['expires_at' => now()->subMinute()]);
        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->lateTask()), ['answers' => $this->answers(3)])->assertStatus(403);

        $grant->update(['expires_at' => now()->addDay()]);
        app(LateGrantService::class)->revoke($grant, $this->employee());
        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->lateTask()), ['answers' => $this->answers(3)])->assertStatus(403);
    }

    public function test_a_released_result_cannot_be_reopened_by_a_grant(): void
    {
        $this->finalizedWithOneMissing();
        Result::where('period_id', $this->period->id)->update(['released_at' => now()]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('already released');
        $this->grant();
    }

    public function test_a_grant_needs_a_finalized_period_a_reason_and_a_pending_task(): void
    {
        $this->finalizedWithOneMissing();
        $svc = app(LateGrantService::class);

        try {
            $svc->grant($this->period, $this->students[1], '   ', 3, $this->employee());
            $this->fail('A reason is required.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }
        try {
            $svc->grant($this->period, $this->students[0], 'x', 3, $this->employee());   // nothing pending
            $this->fail('A student with nothing pending cannot be granted a window.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('no pending', $e->getMessage());
        }

        $open = Period::create(['school_year_id' => $this->period->school_year_id, 'academic_term_id' => $this->period->academic_term_id,
            'form_id' => $this->period->form_id, 'name' => 'Draft', 'status' => 'draft']);
        $this->expectException(\DomainException::class);
        $svc->grant($open, $this->students[1], 'x', 3, $this->employee());
    }

    public function test_a_new_grant_replaces_the_previous_active_one_and_days_are_capped(): void
    {
        $this->finalizedWithOneMissing();
        $first = $this->grant(3);
        $second = $this->grant(99);

        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertNull($second->fresh()->revoked_at);
        $this->assertTrue($second->expires_at->lessThanOrEqualTo(now()->addDays(LateGrantService::MAX_DAYS)->endOfDay()));
        $this->assertCount(1, app(LateGrantService::class)->listing($this->period));
    }

    public function test_cid_can_grant_and_revoke_from_the_monitoring_endpoints(): void
    {
        $this->finalizedWithOneMissing();
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)
            ->postJson(route('cid.teacher-evaluations.students.late-grant', [$this->period->id, $this->students[1]]), ['reason' => 'Absent', 'days' => 2])
            ->assertOk();

        $grant = LateGrant::firstOrFail();
        $this->actingAs($cid)->getJson(route('cid.teacher-evaluations.monitoring', $this->period->id))
            ->assertOk()->assertJsonPath('late_grants.0.reason', 'Absent')->assertJsonPath('late_grants.0.pending', 1);
        $this->actingAs($cid)
            ->postJson(route('cid.teacher-evaluations.late-grants.revoke', [$this->period->id, $grant->id]))->assertOk();
        $this->assertNotNull($grant->fresh()->revoked_at);
    }
}
