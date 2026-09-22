<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Tests\TestCase;

class LeaveTardinessNotificationTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');   // September has ended, so post() needs no override

        $this->vl = LeaveType::create([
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

    private function lateEmployee(string $category, float $vlEarned = 5): User
    {
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
        if ($vlEarned > 0) {
            LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => $vlEarned]);
        }
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-02', 'late_minutes' => 30, 'undertime_minutes' => 0, 'is_locked' => true]);

        return $user;
    }

    public function test_track_a_post_notifies_the_employee_with_the_vl_charge(): void
    {
        $user = $this->lateEmployee('Plantilla Non-Teaching');
        $draft = $this->service()->prepareFor($user, 2026, 9);

        $this->service()->post($draft, User::factory()->create()->id);

        $notification = DatabaseNotification::where('notifiable_id', $user->id)->latest()->first();
        $this->assertNotNull($notification);
        $this->assertSame('Lates & Undertime Deduction', $notification->data['request_type']);
        $this->assertStringContainsString('Vacation Leave', $notification->data['status']);
    }

    public function test_track_b_post_notifies_the_employee_with_the_salary_deduction(): void
    {
        $teacher = $this->lateEmployee('Plantilla Teaching', 0);
        $teacher->update(['salary_grade' => 11, 'salary_step' => 1]);
        \App\Models\SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 30000, 'tranche' => 'T', 'effective_date' => '2026-01-01', 'is_current' => true]);
        $draft = $this->service()->prepareFor($teacher, 2026, 9);

        $this->service()->post($draft, User::factory()->create()->id);

        $notification = DatabaseNotification::where('notifiable_id', $teacher->id)->latest()->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('₱', $notification->data['status']);
    }

    public function test_exactly_one_notification_per_post(): void
    {
        $user = $this->lateEmployee('Plantilla Non-Teaching');
        $draft = $this->service()->prepareFor($user, 2026, 9);

        $this->service()->post($draft, User::factory()->create()->id);

        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $user->id)->count());
    }
}
