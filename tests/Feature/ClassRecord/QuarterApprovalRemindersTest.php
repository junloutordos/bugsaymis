<?php

namespace Tests\Feature\ClassRecord;

use App\Mail\ClassRecord\ClassRecordApprovalDigestMail;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalRemindersTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $acidaa;
    private User $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        Carbon::setTestNow('2026-10-01 08:00:00');
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function notes(User $u): int
    {
        return $u->notifications()->count();
    }

    private function runReminders(): void
    {
        $this->artisan('class-records:send-approval-reminders')->assertExitCode(0);
    }

    private function pending(): Approval
    {
        return $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);
    }

    public function test_an_approval_pending_one_day_triggers_nothing(): void
    {
        Mail::fake();
        $this->pending();
        $before = $this->notes($this->auh);

        Carbon::setTestNow('2026-10-02 09:00:00');
        $this->runReminders();

        $this->assertSame($before, $this->notes($this->auh));
        Mail::assertNothingQueued();
    }

    public function test_pending_three_days_reminds_the_approver_once_with_a_digest_mail(): void
    {
        Mail::fake();
        $a = $this->pending();
        $before = $this->notes($this->auh);

        Carbon::setTestNow('2026-10-04 09:00:00');
        $this->runReminders();
        $this->runReminders();                                       // same day: no duplicate

        $this->assertSame($before + 1, $this->notes($this->auh));
        Mail::assertQueued(ClassRecordApprovalDigestMail::class, 1);
        Mail::assertQueued(ClassRecordApprovalDigestMail::class, fn ($m) => $m->hasTo($this->auh->email));
        $this->assertSame(1, $a->fresh()->reminder_count);
        $this->assertNotNull($a->fresh()->last_reminded_at);
    }

    public function test_the_approver_is_reminded_again_two_days_later(): void
    {
        Mail::fake();
        $this->pending();
        Carbon::setTestNow('2026-10-03 09:00:00');           // 2 days at the stage: first reminder
        $this->runReminders();
        $after = $this->notes($this->auh);

        Carbon::setTestNow('2026-10-04 09:00:00');
        $this->runReminders();
        $this->assertSame($after, $this->notes($this->auh));        // 1 day later: quiet

        Carbon::setTestNow('2026-10-05 09:00:00');           // still under 5 days, so not yet overdue
        $this->runReminders();
        $this->assertSame($after + 1, $this->notes($this->auh));    // 2 days later: reminded again
    }

    public function test_pending_six_days_escalates_to_the_cid_chief_and_the_acidaa_and_is_overdue(): void
    {
        Mail::fake();
        $a = $this->pending();
        $cidBefore = $this->notes($this->cid);
        $acidaaBefore = $this->notes($this->acidaa);

        Carbon::setTestNow('2026-10-07 09:00:00');
        $this->assertTrue($this->svc->isOverdue($a->fresh()));
        $this->runReminders();

        $this->assertSame($cidBefore + 1, $this->notes($this->cid));
        $this->assertSame($acidaaBefore + 1, $this->notes($this->acidaa));
        $this->assertStringContainsString('OVERDUE', $this->cid->notifications()->latest()->first()->data['status'] ?? json_encode($this->cid->notifications()->latest()->first()->data));
    }

    public function test_a_stage_that_is_not_overdue_yet_is_not_flagged(): void
    {
        $a = $this->pending();
        Carbon::setTestNow('2026-10-05 09:00:00');

        $this->assertFalse($this->svc->isOverdue($a->fresh()));
    }

    public function test_a_teacher_is_reminded_when_the_quarter_ends_then_every_three_days(): void
    {
        Mail::fake();
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2026-10-01']);
        $this->makeRecord($this->teacher);

        $this->runReminders();
        $first = $this->notes($this->teacher);
        $this->assertSame(1, $first);

        $this->runReminders();                                        // same day
        $this->assertSame($first, $this->notes($this->teacher));

        Carbon::setTestNow('2026-10-03 08:00:00');
        $this->runReminders();                                        // 2 days later: still quiet
        $this->assertSame($first, $this->notes($this->teacher));

        Carbon::setTestNow('2026-10-04 08:00:00');
        $this->runReminders();                                        // 3 days later
        $this->assertSame($first + 1, $this->notes($this->teacher));
    }

    public function test_no_teacher_reminder_once_submitted_or_without_a_calendar_row(): void
    {
        Mail::fake();
        $record = $this->makeRecord($this->teacher);
        $this->runReminders();                                        // no calendar: nothing
        $this->assertSame(0, $this->notes($this->teacher));

        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2026-10-01']);
        $this->svc->submit($record, 1, $this->teacher, null);
        Cache::flush();
        $this->runReminders();
        $this->assertSame(0, $this->notes($this->teacher));
    }

    public function test_the_last_run_is_recorded(): void
    {
        Cache::forget('class-records.reminders.last-run');

        $this->runReminders();

        $this->assertNotNull(Cache::get('class-records.reminders.last-run'));
    }
}
