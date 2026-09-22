<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessSummaryExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);

        LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    private function hr(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.manage'], ['module' => 'HR', 'description' => 'manage']);
        $role = Role::create(['name' => 'Tardiness Export HR '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function seedOneDeduction(): void
    {
        $user = User::factory()->create(['name' => 'Export Subject', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => LeaveType::where('code', 'VL')->value('id'), 'year' => 2026, 'earned' => 5]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-02', 'late_minutes' => 30, 'undertime_minutes' => 0, 'is_locked' => true]);
        app(LeaveTardinessService::class)->prepareFor($user, 2026, 9);
    }

    public function test_export_requires_the_manage_permission(): void
    {
        $this->seedOneDeduction();

        $this->actingAs(User::factory()->create())
            ->get(route('hr.leave-credits.tardiness.export', ['month' => '2026-09', 'format' => 'xlsx']))
            ->assertForbidden();
    }

    public function test_export_rejects_an_unknown_format(): void
    {
        $this->seedOneDeduction();

        $this->actingAs($this->hr())
            ->get(route('hr.leave-credits.tardiness.export', ['month' => '2026-09', 'format' => 'csv']))
            ->assertSessionHasErrors('format');
    }

    public function test_xlsx_export_downloads_with_the_expected_filename_and_content_type(): void
    {
        $this->seedOneDeduction();

        $response = $this->actingAs($this->hr())
            ->get(route('hr.leave-credits.tardiness.export', ['month' => '2026-09', 'format' => 'xlsx']));

        $response->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('lates-undertime-2026-09.xlsx', $response->headers->get('Content-Disposition'));
    }

    public function test_pdf_export_downloads_with_the_expected_filename_and_content_type(): void
    {
        $this->seedOneDeduction();

        $response = $this->actingAs($this->hr())
            ->get(route('hr.leave-credits.tardiness.export', ['month' => '2026-09', 'format' => 'pdf']));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('lates-undertime-2026-09.pdf', $response->headers->get('Content-Disposition'));
    }
}
