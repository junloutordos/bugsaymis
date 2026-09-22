<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessSummaryQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');   // September has ended, so post() needs no override

        LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employeeWithLates(string $name, float $vl = 5): User
    {
        $user = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => LeaveType::where('code', 'VL')->value('id'), 'year' => 2026, 'earned' => $vl]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-02', 'late_minutes' => 30, 'undertime_minutes' => 0, 'is_locked' => true]);

        return $user;
    }

    public function test_summary_includes_posted_and_draft_rows_with_a_ledger_reference_only_when_posted(): void
    {
        $bravo = $this->employeeWithLates('Bravo');
        $alpha = $this->employeeWithLates('Alpha');
        $draft = $this->service()->prepareFor($bravo, 2026, 9);
        $toPost = $this->service()->prepareFor($alpha, 2026, 9);
        $posted = $this->service()->post($toPost, User::factory()->create()->id);

        $rows = $this->service()->summaryRows(2026, 9);

        $this->assertSame(['Alpha', 'Bravo'], $rows->pluck('user.name')->all());

        $postedRow = $rows->firstWhere('user.name', 'Alpha');
        $this->assertSame('posted', $postedRow['status']);
        $this->assertSame(0.062, $postedRow['day_equivalent']);
        $this->assertStringStartsWith('VL#', $postedRow['ledger_reference']);

        $draftRow = $rows->firstWhere('user.name', 'Bravo');
        $this->assertSame('draft', $draftRow['status']);
        $this->assertNull($draftRow['ledger_reference']);
    }

    public function test_summary_is_empty_for_a_month_with_no_deductions(): void
    {
        $this->assertCount(0, $this->service()->summaryRows(2026, 9));
    }
}
