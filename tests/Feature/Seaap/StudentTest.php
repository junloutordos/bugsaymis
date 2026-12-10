<?php

namespace Tests\Feature\Seaap;

use App\Models\ALP\AlpMembership;
use App\Models\HR\OnlinePunchNetworkRule;
use App\Models\Seaap\Period;
use App\Models\Seaap\Response;
use App\Models\Seaap\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesSeaapFixtures;
use Tests\TestCase;

class StudentTest extends TestCase
{
    use CreatesSeaapFixtures, RefreshDatabase;

    private AlpMembership $member;

    private Period $period;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->member($this->club());
        $this->period = $this->opened();
        $this->task = Task::firstOrFail();
    }

    private function asStudent(?int $studentId = null, array $session = [])
    {
        $pisay = DB::table('students')->where('id', $studentId ?? $this->member->student_id)->value('pisaysystemID');

        return $this->withSession(['student_pisaysystemID' => $pisay, 'student_grade_level' => 8] + $session);
    }

    private function payload(array $over = []): array
    {
        return $over + ['answers' => $this->answers(4), 'strengths' => 'Clear demos', 'suggestions' => 'Start on time'];
    }

    private function accept(): void
    {
        $this->asStudent()->post(route('student-portal.alp-evaluation.accept'), ['agree' => true])->assertRedirect();
    }

    private function submit(array $over = [])
    {
        return $this->asStudent()->postJson(route('student-portal.alp-evaluation.submit', $this->task->id), $this->payload($over));
    }

    public function test_the_page_names_the_members_own_adviser(): void
    {
        $props = $this->asStudent()->get(route('student-portal.alp-evaluation.index'))->assertOk()->viewData('page')['props'];

        $this->assertSame('Robotics', $props['task']['club']);
        $this->assertFalse($props['task']['acknowledged']);
        $this->assertSame('Robotics', $props['studentPortal']['alpEvaluation']['club']);
    }

    public function test_consent_comes_before_any_answer(): void
    {
        $this->submit()->assertForbidden();
        $this->accept();
        $this->submit()->assertOk();
    }

    public function test_every_rating_and_both_comments_are_required(): void
    {
        $this->accept();
        $short = $this->answers(4);
        unset($short[20]);

        $this->submit(['answers' => $short])->assertStatus(422);
        $this->submit(['strengths' => '   '])->assertStatus(422);
        $this->submit(['suggestions' => ''])->assertStatus(422);
        $this->submit(['answers' => [1 => 6] + $this->answers()])->assertStatus(422);
        $this->assertSame(0, Response::count());
    }

    public function test_the_stored_response_cannot_be_traced_to_the_student(): void
    {
        $this->accept();
        $this->submit()->assertOk();

        $response = Response::firstOrFail();
        $this->assertSame((int) $this->task->adviser_id, (int) $response->adviser_id);
        $this->assertSame('4', substr($response->id, 14, 1)); // random UUID, not a time-ordered one
        foreach (['student_id', 'task_id', 'created_at'] as $column) {
            $this->assertNotContains($column, Schema::getColumnListing('seaap_responses'));
        }
        $this->task->refresh();
        $this->assertSame('submitted', $this->task->status);
        $this->assertNull($this->task->draft);
    }

    public function test_a_second_submit_is_refused(): void
    {
        $this->accept();
        $this->submit()->assertOk();
        $this->submit()->assertStatus(409);

        $this->assertSame(1, Response::count());
    }

    public function test_a_draft_is_kept_and_offered_back(): void
    {
        $this->accept();
        $this->asStudent()->putJson(route('student-portal.alp-evaluation.draft', $this->task->id), ['answers' => [3 => 2], 'strengths' => 'So far'])->assertOk();

        $props = $this->asStudent()->get(route('student-portal.alp-evaluation.index'))->viewData('page')['props'];
        $this->assertSame(2, ((array) $props['draft']['answers'])[3]);
        $this->assertSame('So far', $props['draft']['strengths']);
    }

    public function test_staff_viewing_as_the_student_cannot_read_or_write(): void
    {
        $this->accept();
        $this->task->update(['draft' => ['strengths' => 'secret'], 'status' => 'in_progress']);
        $as = fn () => $this->asStudent(null, ['student_impersonated_by' => 1]);

        $this->assertSame('', $as()->get(route('student-portal.alp-evaluation.index'))->viewData('page')['props']['draft']['strengths']);
        $as()->postJson(route('student-portal.alp-evaluation.submit', $this->task->id), $this->payload())->assertForbidden();
    }

    public function test_off_campus_is_refused_when_the_period_requires_campus(): void
    {
        OnlinePunchNetworkRule::create(['label' => 'Campus', 'cidr' => '203.0.113.0/24', 'is_active' => true]);
        $this->period->update(['campus_only' => true]);

        $this->asStudent()->post(route('student-portal.alp-evaluation.accept'), ['agree' => true])->assertForbidden();
        $this->assertTrue($this->asStudent()->get(route('student-portal.alp-evaluation.index'))->viewData('page')['props']['campus_blocked']);
        $this->asStudent()->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post(route('student-portal.alp-evaluation.accept'), ['agree' => true])->assertRedirect();
    }

    public function test_a_student_without_a_club_sees_nothing_and_cannot_touch_anothers_task(): void
    {
        $outsider = (int) DB::table('students')->insertGetId(['lastname' => 'Out', 'firstname' => 'Sid', 'pisaysystemID' => 'OUT-1']);

        $props = $this->asStudent($outsider)->get(route('student-portal.alp-evaluation.index'))->viewData('page')['props'];
        $this->assertNull($props['task']);
        $this->assertNull($props['studentPortal']['alpEvaluation']);
        $this->asStudent($outsider)->postJson(route('student-portal.alp-evaluation.submit', $this->task->id), $this->payload())->assertNotFound();
    }

    public function test_nothing_can_be_submitted_after_closing(): void
    {
        $this->accept();
        $this->period->update(['status' => 'closed']);

        $this->submit()->assertNotFound();
    }
}
