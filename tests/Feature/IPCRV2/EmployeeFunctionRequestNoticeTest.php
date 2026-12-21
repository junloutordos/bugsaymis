<?php

namespace Tests\Feature\IPCRV2;

use App\Mail\EmployeeFunctionRequestMail;
use App\Models\AgencyOutcome;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\PerformanceIndicator;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\AuditLogPresenter;
use App\Services\EmployeeFunctionRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmployeeFunctionRequestNoticeTest extends TestCase
{
    use RefreshDatabase;

    private EmployeeFunctionRequestService $svc;
    private User $chief;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->svc = app(EmployeeFunctionRequestService::class);
        $this->chief = User::factory()->create();
        $division = Division::create(['division_name' => 'CID ' . uniqid(), 'acronym' => 'C' . random_int(10, 99), 'division_chief_id' => $this->chief->id]);
        $this->employee = User::factory()->create(['division_id' => $division->id]);
    }

    private function file(?User $employee = null)
    {
        $employee ??= $this->employee;
        $period = IPCRRatingPeriod::firstOrCreate(['label' => 'x'], ['year' => 2026, 'semester' => 1, 'status' => 'open']);
        $ipcr = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id, 'status' => 'New Target']);
        $outcome = AgencyOutcome::firstOrCreate(['outcome' => 'Core Functions']);
        $indicator = PerformanceIndicator::firstOrCreate(['agency_outcome_id' => $outcome->id, 'description' => 'x']);
        $plan = WorkDistributionPlan::create(['performance_indicator_id' => $indicator->id, 'success_indicator' => 'P', 'fiscal_year' => (int) now()->format('Y')]);

        return $this->svc->fileAdd($employee, $ipcr, 'support', 'Inventory', null, [$plan->id], 'Weekly work');
    }

    public function test_approver_is_notified_in_app_and_by_queued_mail_when_filed(): void
    {
        $this->file();

        $this->assertSame(1, $this->chief->notifications()->count());
        Mail::assertQueued(EmployeeFunctionRequestMail::class, fn ($m) => $m->hasTo($this->chief->email) && $m->recipient->id === $this->chief->id);
        $this->assertSame(0, $this->employee->notifications()->count());
    }

    public function test_employee_is_notified_when_decided_with_the_decline_note(): void
    {
        $r = $this->file();
        $this->svc->decline($this->chief, $r, 'Not part of your unit.');

        $this->assertSame(1, $this->employee->notifications()->count());
        Mail::assertQueued(EmployeeFunctionRequestMail::class, fn ($m) => $m->hasTo($this->employee->email) && str_contains($m->render(), 'Not part of your unit.'));

        $r2 = $this->file(User::factory()->create(['division_id' => $this->employee->division_id]));
        $this->svc->approve($this->chief, $r2);
        Mail::assertQueued(EmployeeFunctionRequestMail::class, fn ($m) => $m->hasTo($r2->employee->email) && str_contains($m->headline, 'approved'));
    }

    public function test_each_action_writes_a_readable_audit_row(): void
    {
        $r = $this->file();
        $this->svc->withdraw($this->employee, $r);
        $r2 = $this->file(User::factory()->create(['division_id' => $this->employee->division_id]));
        $this->svc->decline($this->chief, $r2, 'No.');

        foreach (['ipcr.function_request.filed', 'ipcr.function_request.cancelled', 'ipcr.function_request.declined'] as $action) {
            $log = AuditLog::where('action', $action)->first();
            $this->assertNotNull($log, $action);
            $this->assertArrayHasKey($action, AuditLogPresenter::PHRASES);
            $this->assertStringStartsWith(AuditLogPresenter::PHRASES[$action], AuditLogPresenter::describe($action, 'function request', null));
        }
    }

    public function test_no_error_when_approver_missing_or_mail_fails(): void
    {
        $lonely = User::factory()->create();   // no division, no OCD user: nobody to notify
        $r = $this->file($lonely);
        $this->assertTrue($r->isPending());

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $again = $this->file(User::factory()->create(['division_id' => $this->employee->division_id]));
        $this->assertTrue($again->isPending());
    }
}
