<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\ReminderRun;
use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $teacher;
    private $auh;
    private ImprovementPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        [, [$this->teacher], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $this->plan = ImprovementPlan::first();
        $this->plan->update(['status' => 'approved']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function run_(string $now): int
    {
        return app(ReminderService::class)->run(Carbon::parse($now));
    }

    private function action(string $due, string $status = 'pending'): PlanAction
    {
        return $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => $due, 'status' => $status]);
    }

    private function notes($user): int
    {
        return $user->notifications()->count();
    }

    public function test_an_action_due_within_three_days_reminds_teacher_and_auh_once(): void
    {
        $this->action('2026-10-12');

        $this->assertSame(2, $this->run_('2026-10-10 06:30'));
        $this->assertSame(1, $this->notes($this->teacher));
        $this->assertSame(1, $this->notes($this->auh));

        $this->assertSame(0, $this->run_('2026-10-10 18:00')); // same day again
        $this->assertSame(0, $this->run_('2026-10-11 06:30')); // heads-up is only sent once
        $this->assertSame(1, $this->notes($this->teacher));
    }

    public function test_overdue_reminds_the_next_day_then_weekly(): void
    {
        $this->action('2026-10-05');

        $this->assertSame(2, $this->run_('2026-10-10 06:30'));
        $this->assertSame(0, $this->run_('2026-10-10 18:00'));
        $this->assertSame(0, $this->run_('2026-10-16 06:30')); // 6 days later
        $this->assertSame(2, $this->run_('2026-10-17 06:30')); // 7 days later
        $this->assertSame(2, $this->notes($this->teacher));
    }

    public function test_a_heads_up_on_the_due_day_is_followed_by_one_overdue_notice_the_next_day(): void
    {
        $this->action('2026-10-12');

        $this->assertSame(2, $this->run_('2026-10-12 06:30'));
        $this->assertSame(2, $this->run_('2026-10-13 06:30'));
        $this->assertSame(0, $this->run_('2026-10-14 06:30'));
    }

    public function test_done_dropped_far_future_and_unapproved_plans_never_remind(): void
    {
        $this->action('2026-10-11', 'done');
        $this->action('2026-10-11', 'dropped');
        $this->action('2026-10-30');
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));

        $this->action('2026-10-11');
        $this->plan->update(['status' => 'completed']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
        $this->plan->update(['status' => 'draft']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
    }

    public function test_a_scheduled_conference_reminds_the_day_before_only(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $conference = Conference::first();
        $conference->update(['status' => 'scheduled', 'scheduled_at' => '2026-10-11 09:00']);

        $this->assertSame(0, $this->run_('2026-10-09 06:30')); // two days out
        $this->assertSame(3, $this->run_('2026-10-10 06:30')); // teacher + AUH + chief
        $this->assertSame(0, $this->run_('2026-10-10 18:00'));
        $this->assertSame(1, $this->notes($chief));

        $conference->update(['status' => 'held', 'last_reminded_on' => null]);
        $this->assertSame(0, $this->run_('2026-10-10 06:30')); // held conferences never remind
        $conference->update(['status' => 'cancelled']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
    }

    public function test_a_stalled_plan_nudges_the_party_it_is_waiting_on_weekly(): void
    {
        $this->plan->update(['status' => 'awaiting_teacher']);
        DB::table('teacher_eval_improvement_plans')->where('id', $this->plan->id)->update(['updated_at' => '2026-10-01 08:00:00']);

        $this->assertSame(0, $this->run_('2026-10-07 06:30')); // 6 days: not stale yet
        $this->assertSame(1, $this->run_('2026-10-09 06:30')); // 8 days
        $this->assertSame(1, $this->notes($this->teacher));
        $this->assertSame(0, $this->run_('2026-10-09 18:00'));
        $this->assertSame(0, $this->run_('2026-10-15 06:30'));
        $this->assertSame(1, $this->run_('2026-10-16 06:30')); // a week later, and the nudge did not reset the staleness clock
        $this->assertSame(2, $this->notes($this->teacher));
    }

    public function test_stalled_stages_route_to_the_right_party(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $stale = fn (string $status) => tap($this->plan)->update(['status' => $status]);
        $age = fn () => DB::table('teacher_eval_improvement_plans')->where('id', $this->plan->id)->update(['updated_at' => '2026-09-01 08:00:00', 'last_reminded_on' => null]); // reset in the DB: the model instance does not see the earlier run's stamp

        $stale('draft'); $age();
        $this->run_('2026-10-09 06:30');
        $this->assertSame(1, $this->notes($this->auh));

        $stale('awaiting_chief'); $age();
        $this->run_('2026-10-09 06:30');
        $this->assertSame(1, $this->notes($chief));
        $this->assertSame(0, $this->notes($this->teacher));
    }

    public function test_an_inactive_teacher_is_skipped_without_breaking_the_run(): void
    {
        DB::table('users')->where('id', $this->teacher->id)->update(['status' => 'inactive']);
        $this->action('2026-10-12');

        $this->assertSame(1, $this->run_('2026-10-10 06:30'));
        $this->assertSame(0, $this->notes($this->teacher));
        $this->assertSame(1, $this->notes($this->auh));
    }

    public function test_every_run_writes_a_heartbeat_and_stale_is_visible(): void
    {
        $svc = app(ReminderService::class);
        $this->assertNull($svc->lastRun());
        $this->assertTrue($svc->isStale(Carbon::parse('2026-10-10 06:30')));

        $this->run_('2026-10-10 06:30');
        $this->run_('2026-10-11 06:30');

        $this->assertSame(2, ReminderRun::count());
        $this->assertSame('2026-10-11 06:30', $svc->lastRun()->ran_at->format('Y-m-d H:i'));
        $this->assertFalse($svc->isStale(Carbon::parse('2026-10-12 06:00')));  // 23.5 h
        $this->assertTrue($svc->isStale(Carbon::parse('2026-10-12 19:00')));   // 36.5 h
    }

    public function test_the_command_is_registered_and_scheduled_daily(): void
    {
        $this->artisan('teacher-eval:send-reminders')->assertSuccessful();
        $this->assertSame(1, ReminderRun::count());

        Artisan::call('schedule:list');
        $this->assertStringContainsString('teacher-eval:send-reminders', Artisan::output());
    }
}
