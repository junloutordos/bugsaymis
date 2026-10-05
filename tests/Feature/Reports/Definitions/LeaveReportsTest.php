<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\Reports\Definitions\Leave\LeaveBalancesReport;
use App\Services\Reports\Definitions\Leave\LeaveSummaryReport;
use App\Services\Reports\Definitions\Leave\LeaveTurnaroundReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class LeaveReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function runReport(ReportDefinition $definition, array $input = []): ReportResult
    {
        $viewer = $this->viewerWith(['reports.leave', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, $input), $viewer);
    }

    private function type(string $code, string $name): LeaveType
    {
        return LeaveType::create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }

    private function leave(User $u, LeaveType $t, string $from, float $days, string $status, array $extra = []): LeaveApplication
    {
        return LeaveApplication::create(array_merge([
            'user_id' => $u->id, 'leave_type_id' => $t->id, 'date_from' => $from, 'date_to' => $from,
            'days_applied' => $days, 'status' => $status,
        ], $extra));
    }

    public function test_leave_summary_groups_by_type_and_status(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $sl = $this->type('SL', 'Sick Leave');
        $u = $this->employee();
        $this->leave($u, $vl, '2026-03-02', 2, 'approved');
        $this->leave($u, $vl, '2026-03-10', 1, 'pending');
        $this->leave($u, $vl, '2026-03-12', 1, 'rejected');
        $this->leave($u, $sl, '2026-03-15', 3, 'approved');
        $this->leave($u, $sl, '2026-05-15', 9, 'approved'); // outside range

        $result = $this->runReport(app(LeaveSummaryReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $vlRow = $result->rows->firstWhere('leave_type', 'Vacation Leave');

        $this->assertEquals(3, $vlRow['applications']);
        $this->assertEquals(1, $vlRow['approved']);
        $this->assertEquals(1, $vlRow['pending']);
        $this->assertEquals(1, $vlRow['rejected']);
        $this->assertEquals(2.0, $vlRow['days_approved']);
        $this->assertEquals(3.0, $result->rows->firstWhere('leave_type', 'Sick Leave')['days_approved']);
    }

    public function test_leave_summary_excludes_non_employees(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $student = $this->employee(['account_type' => 'student']);
        $this->leave($student, $vl, '2026-03-02', 1, 'approved');

        $this->assertCount(0, $this->runReport(app(LeaveSummaryReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'])->rows);
    }

    public function test_leave_balances_show_vl_and_sl_for_plantilla_only(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $sl = $this->type('SL', 'Sick Leave');
        $plantilla = $this->employee(['name' => 'Plantilla Pat', 'emp_category' => 'Plantilla Teaching']);
        $cos = $this->employee(['name' => 'Cos Carl', 'emp_category' => 'COS Teaching']);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 10, 'used' => 2]);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $sl->id, 'year' => 2026, 'earned' => 5, 'used' => 0]);
        LeaveCredit::create(['user_id' => $cos->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 99]);
        LeaveCredit::create(['user_id' => $plantilla->id, 'leave_type_id' => $vl->id, 'year' => 2025, 'earned' => 77]);

        $result = $this->runReport(app(LeaveBalancesReport::class), ['year' => 2026]);

        $this->assertSame(['Plantilla Pat'], $result->rows->pluck('name')->all());
        $this->assertEquals(8.0, $result->rows->first()['vl_balance']);
        $this->assertEquals(5.0, $result->rows->first()['sl_balance']);
    }

    public function test_leave_turnaround_measures_days_to_decision(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $u = $this->employee(['name' => 'Ana']);
        $done = $this->leave($u, $vl, '2026-03-02', 1, 'approved', ['control_no' => 'LV-1', 'approved_at' => '2026-03-05 12:00:00']);
        $done->forceFill(['created_at' => '2026-03-01 12:00:00'])->save();
        $open = $this->leave($u, $vl, '2026-03-10', 1, 'pending', ['control_no' => 'LV-2']);
        $open->forceFill(['created_at' => '2026-03-08 12:00:00'])->save();

        $result = $this->runReport(app(LeaveTurnaroundReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $approved = $result->rows->firstWhere('control_no', 'LV-1');
        $pending = $result->rows->firstWhere('control_no', 'LV-2');

        $this->assertEquals(4.0, $approved['days_to_decision']);
        $this->assertNull($pending['days_to_decision']);
        $this->assertSame(1, $result->summary[0]['value']);     // in process
        $this->assertEquals(4.0, $result->summary[1]['value']); // average days to decision
        $this->assertSame('doughnut', $result->chart['type']);
    }

    public function test_leave_turnaround_with_nothing_decided_has_zero_average(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $this->leave($this->employee(), $vl, '2026-03-10', 1, 'pending', ['control_no' => 'LV-9']);

        $result = $this->runReport(app(LeaveTurnaroundReport::class), ['date_from' => '2026-01-01', 'date_to' => '2026-12-31']);

        $this->assertEquals(0, $result->summary[1]['value']);
    }

    public function test_leave_turnaround_uses_the_rejecting_stage_timestamp_for_rejections(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $u = $this->employee();
        $rej = $this->leave($u, $vl, '2026-03-10', 1, 'rejected', [
            'control_no' => 'LV-R', 'hr_officer_action' => 'rejected', 'hr_officer_at' => '2026-03-03 12:00:00',
        ]);
        $rej->forceFill(['created_at' => '2026-03-01 12:00:00'])->save();

        $result = $this->runReport(app(LeaveTurnaroundReport::class), ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $row = $result->rows->firstWhere('control_no', 'LV-R');

        $this->assertSame('2026-03-03', $row['decided_on']);
        $this->assertEquals(2.0, $row['days_to_decision']);
        $this->assertEquals(2.0, $result->summary[1]['value']);
    }

    public function test_leave_balances_exclude_inactive_employees(): void
    {
        $vl = $this->type('VL', 'Vacation Leave');
        $active = $this->employee(['name' => 'Active Ann', 'emp_category' => 'Plantilla Teaching']);
        $retired = $this->employee(['name' => 'Retired Rae', 'emp_category' => 'Plantilla Teaching', 'status' => 'inactive']);
        LeaveCredit::create(['user_id' => $active->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 3]);
        LeaveCredit::create(['user_id' => $retired->id, 'leave_type_id' => $vl->id, 'year' => 2026, 'earned' => 40]);

        $result = $this->runReport(app(LeaveBalancesReport::class), ['year' => 2026]);

        $this->assertSame(['Active Ann'], $result->rows->pluck('name')->all());
        $this->assertEquals(3.0, $result->summary[1]['value']);
    }
}
