<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2ProgressReport;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2ReminderService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgressReminderTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;
    private User $chief;
    private User $employee;
    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
        ]);

        $this->chief = User::factory()->create();
        $this->chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief'])->id);
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $this->chief->id]);
        $this->employee = User::factory()->create(['division_id' => $div->id]);

        // Approved 2026-02-10: only the February cycle (ends 02-28) is owed for this test.
        $this->record = IpcrV2Record::create([
            'user_id' => $this->employee->id, 'rating_period_id' => $this->period->id,
            'status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, 'target_approved_at' => '2026-02-10 09:00:00',
        ]);
    }

    private function remind(string $today, bool $dry = false): array
    {
        return app(IpcrV2ReminderService::class)->run(Carbon::parse($today), $dry);
    }

    public function test_due_then_overdue_then_escalated_each_exactly_once(): void
    {
        // Feb ended 02-28. 03-03 = inside grace → due.
        $r = $this->remind('2026-03-03');
        $this->assertSame(1, $r['sent']['ratee_due']);
        $this->assertSame(0, $r['sent']['ratee_overdue']);

        // Running again the same day sends nothing new.
        $this->assertSame(0, array_sum($this->remind('2026-03-03')['sent']));

        // 03-10 → overdue: employee + supervisor (Division Chief), not yet escalated.
        $r = $this->remind('2026-03-10');
        $this->assertSame(1, $r['sent']['ratee_overdue']);
        $this->assertSame(1, $r['sent']['rater_overdue']);
        $this->assertSame(0, $r['sent']['escalated']);

        // Escalation goes to the Division Chief only when they are not already the supervisor — here they are, so skipped.
        $r = $this->remind('2026-03-20');
        $this->assertSame(0, $r['sent']['escalated']);
        $this->assertSame(0, array_sum($r['sent']));
    }

    public function test_escalation_reaches_the_division_chief_when_someone_else_supervises(): void
    {
        // An Academic Unit Head supervises the employee; the Division Chief is the escalation target.
        $auh = User::factory()->create(['division_id' => $this->employee->division_id]);
        $unit = \App\Models\FacultyLoading\SchoolYear::create(['name' => '2025-2026', 'is_current' => true, 'start_date' => '2025-06-01', 'end_date' => '2026-03-31']);
        $academic = \App\Models\FacultyLoading\AcademicUnit::create(['code' => 'MATH', 'name' => 'Math', 'unit_type' => 'department', 'school_year_id' => $unit->id, 'head_user_id' => $auh->id, 'is_active' => true]);
        $this->employee->forceFill(['academic_unit_id' => $academic->id])->save();

        $r = $this->remind('2026-03-20'); // 20 days after Feb 28
        $this->assertSame(1, $r['sent']['rater_overdue']);
        $this->assertSame(1, $r['sent']['escalated']);
        $this->assertDatabaseHas('ipcr_v2_reminder_log', ['ipcr_v2_id' => $this->record->id, 'stage' => 'escalated', 'recipient_id' => $this->chief->id]);
        $this->assertDatabaseHas('ipcr_v2_reminder_log', ['ipcr_v2_id' => $this->record->id, 'stage' => 'rater_overdue', 'recipient_id' => $auh->id]);
    }

    public function test_dry_run_records_and_sends_nothing(): void
    {
        $r = $this->remind('2026-03-10', true);

        $this->assertSame(1, $r['sent']['ratee_overdue']);
        $this->assertDatabaseCount('ipcr_v2_reminder_log', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_submitted_report_waiting_for_review_nudges_the_supervisor(): void
    {
        IpcrV2ProgressReport::create([
            'ipcr_v2_id' => $this->record->id, 'cycle_key' => '2026-02', 'cycle_start' => '2026-02-01', 'cycle_end' => '2026-02-28',
            'narrative' => 'Done.', 'status' => 'submitted', 'submitted_at' => '2026-03-01 09:00:00', 'submitted_by' => $this->employee->id,
        ]);

        $this->assertSame(0, $this->remind('2026-03-04')['sent']['rater_review']);
        $this->assertSame(1, $this->remind('2026-03-06')['sent']['rater_review']);
        $this->assertSame(0, $this->remind('2026-03-07')['sent']['rater_review']);
    }

    public function test_stale_cycles_closed_periods_and_off_cadence_are_not_nagged(): void
    {
        // On 05-10 the Feb and Mar cycles ended over 30 days ago (still overdue in monitoring, but no longer nagged);
        // only April (ended 04-30) is reminded.
        $r = $this->remind('2026-05-10');
        $this->assertSame(1, $r['sent']['ratee_overdue']);
        $this->assertSame(['2026-04'], \DB::table('ipcr_v2_reminder_log')->distinct()->pluck('cycle_key')->all());
        \DB::table('ipcr_v2_reminder_log')->delete();

        $this->period->update(['progress_cadence' => 'off']);
        $this->assertSame(0, array_sum($this->remind('2026-03-10')['sent']));

        $this->period->update(['progress_cadence' => 'monthly', 'status' => 'closed']);
        $this->assertSame(0, array_sum($this->remind('2026-03-10')['sent']));
    }

    public function test_artisan_command_runs_and_reports(): void
    {
        Carbon::setTestNow('2026-03-10');
        $this->artisan('ipcr-v2:progress-reminders', ['--dry-run' => true])->expectsOutputToContain('Would send')->assertSuccessful();
    }
}
