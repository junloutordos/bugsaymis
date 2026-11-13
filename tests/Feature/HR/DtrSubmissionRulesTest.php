<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrSubmission;
use App\Models\HR\Holiday;
use App\Models\User;
use App\Services\HR\DtrSubmissionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DtrSubmissionRulesTest extends TestCase
{
    use RefreshDatabase;

    private DtrSubmissionService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 09:00:00');
        $this->svc = app(DtrSubmissionService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plantilla(): User
    {
        return User::factory()->create(['emp_category' => 'Plantilla Non-Teaching', 'status' => 'active']);
    }

    private function cos(): User
    {
        return User::factory()->create(['emp_category' => 'COS Non Teaching', 'status' => 'active']);
    }

    private function row(User $u, string $from, string $to, string $status = 'approved'): DtrSubmission
    {
        return DtrSubmission::create([
            'user_id' => $u->id, 'group' => $this->svc->groupFor($u), 'date_from' => $from, 'date_to' => $to, 'status' => $status,
        ]);
    }

    private function fails(callable $fn, string $key): void
    {
        try {
            $fn();
            $this->fail("Expected validation error on {$key}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    public function test_group_for_categories(): void
    {
        $this->assertSame('plantilla', $this->svc->groupFor($this->plantilla()));
        $this->assertSame('non_plantilla', $this->svc->groupFor($this->cos()));
        $this->assertNull($this->svc->groupFor(User::factory()->create(['emp_category' => null])));
    }

    public function test_plantilla_first_period_is_november_with_due_and_lock_dates(): void
    {
        $u = $this->plantilla();
        $p = $this->svc->nextPeriod($u);

        $this->assertSame('2026-11-01', $p['from']->toDateString());
        $this->assertSame('2026-11-30', $p['to']->toDateString());
        $this->assertSame('2026-12-05', $this->svc->dueDate($u)->toDateString());
        $this->assertSame('2026-12-09', $this->svc->lockDate($u)->toDateString());
    }

    public function test_whole_day_holiday_pushes_lock_date_but_partial_does_not(): void
    {
        $u = $this->plantilla();
        Holiday::create(['name' => 'Half', 'holiday_date' => '2026-12-02', 'type' => 'regular', 'applies_to' => 'all',
            'coverage' => 'am', 'is_recurring' => false, 'is_active' => true]);
        $this->assertSame('2026-12-09', $this->svc->lockDate($u)->toDateString());

        Holiday::create(['name' => 'Whole', 'holiday_date' => '2026-12-03', 'type' => 'regular', 'applies_to' => 'all',
            'coverage' => 'full', 'is_recurring' => false, 'is_active' => true]);
        $this->assertSame('2026-12-10', $this->svc->lockDate($u)->toDateString());
    }

    public function test_non_plantilla_period_is_open_ended_with_reference_cycle(): void
    {
        $u = $this->cos();
        $p = $this->svc->nextPeriod($u);

        $this->assertSame('2026-11-01', $p['from']->toDateString());
        $this->assertNull($p['to']);
        $this->assertSame('2026-11-15', $this->svc->referenceEnd($u)->toDateString());
        $this->assertSame('2026-11-20', $this->svc->dueDate($u)->toDateString());
    }

    public function test_covered_through_follows_submitted_and_approved_rows_only(): void
    {
        $u = $this->cos();
        $this->assertSame('2026-10-31', $this->svc->coveredThrough($u)->toDateString());

        $this->row($u, '2026-11-01', '2026-11-14', 'approved');
        $this->row($u, '2026-11-15', '2026-11-30', 'returned');

        $this->assertSame('2026-11-14', $this->svc->coveredThrough($u)->toDateString());
        $this->assertSame('2026-11-15', $this->svc->nextPeriod($u)['from']->toDateString());
    }

    public function test_cos_cross_month_range_is_accepted(): void
    {
        $u = $this->cos();
        $this->row($u, '2026-11-01', '2026-11-15');

        $this->svc->validateRange($u, '2026-11-16', '2026-12-05');
        $this->assertTrue(true);
    }

    public function test_cos_range_must_start_after_covered_day_and_not_overlap(): void
    {
        $u = $this->cos();
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-03', '2026-11-14'), 'date_from');

        $this->row($u, '2026-11-01', '2026-11-15');
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-10', '2026-11-20'), 'date_from');
    }

    public function test_cos_range_rejects_future_end_and_over_31_days(): void
    {
        $u = $this->cos();
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-01', '2026-12-07'), 'date_to');
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-01', '2026-12-02'), 'date_to'); // 32 days
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-01', '2026-10-31'), 'date_to');
    }

    public function test_plantilla_must_submit_exact_ended_month(): void
    {
        $u = $this->plantilla();
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-01', '2026-11-15'), 'date_to');

        $this->svc->validateRange($u, '2026-11-01', '2026-11-30');

        Carbon::setTestNow('2026-11-29 09:00:00');
        $this->fails(fn () => $this->svc->validateRange($u, '2026-11-01', '2026-11-30'), 'date_to');
    }
}
