<?php

namespace Tests\Feature\HR;

use App\Models\AuditLog;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeaveRecallSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $code): LeaveType
    {
        return LeaveType::create([
            'code' => $code, 'name' => $code.' Leave', 'is_creditable' => false, 'is_deductible' => false,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    /** Re-run the data part of the migration against freshly created types. */
    private function runBackfill(): void
    {
        $migration = require base_path('database/migrations/2026_12_17_100000_add_leave_recall.php');
        $migration->backfill();
    }

    public function test_vl_and_fl_are_recallable_after_backfill(): void
    {
        $vl = $this->type('VL');
        $fl = $this->type('FL');
        $this->runBackfill();

        $this->assertTrue($vl->fresh()->recallable);
        $this->assertTrue($fl->fresh()->recallable);
    }

    public function test_other_types_are_not_recallable(): void
    {
        $sl = $this->type('SL');
        $this->runBackfill();

        $this->assertFalse($sl->fresh()->recallable);
    }

    public function test_decide_permission_goes_to_the_ocd_role(): void
    {
        $ocd = Role::create(['name' => 'OCD']);
        $this->runBackfill();

        $id = Permission::where('name', 'hr.leave.recall.decide')->value('id');
        $this->assertNotNull($id);
        $this->assertTrue(DB::table('permission_role')->where('permission_id', $id)->where('role_id', $ocd->id)->exists());
        $this->assertNotNull(Permission::where('name', 'hr.leave.monitor.view')->value('id'));
    }

    public function test_leave_recall_belongs_to_application_and_users(): void
    {
        $leave = LeaveApplication::create([
            'user_id' => User::factory()->create()->id, 'leave_type_id' => $this->type('VL')->id,
            'date_from' => now()->addDay()->toDateString(), 'date_to' => now()->addDay()->toDateString(),
            'dates' => [now()->addDay()->toDateString()], 'days_applied' => 1, 'status' => 'approved',
        ]);
        $chief = User::factory()->create();

        $recall = LeaveRecall::create([
            'recall_no' => 'RC-2026-0001', 'leave_application_id' => $leave->id,
            'dates' => [now()->addDay()->toDateString()], 'days' => 1, 'exigency' => 'Year-end audit requires presence.',
            'status' => LeaveRecall::STATUS_RECOMMENDED, 'recommended_by' => $chief->id, 'recommended_at' => now(),
        ]);

        $this->assertTrue($leave->recalls->first()->is($recall));
        $this->assertTrue($recall->recommendedBy->is($chief));
        $this->assertSame([now()->addDay()->toDateString()], $recall->dates);
    }

    public function test_filing_rules_update_toggles_recallable_and_audits_it(): void
    {
        $type = $this->type('SL');
        $role = Role::create(['name' => 'R'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hr.leave.rules.manage'], ['module' => 'HR', 'description' => 'x']));
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user->fresh())->put(route('hr.leave.rules.update', $type), [
            'min_days_notice' => 0, 'max_days_after' => 30, 'allows_late_filing' => true,
            'allow_date_range' => true, 'counts_calendar_days' => false, 'recallable' => true,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($type->fresh()->recallable);
        $this->assertTrue((bool) AuditLog::where('action', 'leave.filing_rules.updated')->firstOrFail()->new_values['recallable']);
    }
}
