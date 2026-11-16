<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetOnlinePunchMonitoringTool;
use App\Services\Atlas\Dyna\Tools\GetWfhMonitoringTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WfhAndPunchMonitoringToolsTest extends TestCase
{
    use RefreshDatabase;

    private Division $cid;
    private Division $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->other = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(10, 0));
    }

    private function person(string $name, ?Division $div, string $role = 'Staff', array $perms = []): User
    {
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id]);
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($perms as $p) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id]);
        }
        $u->roles()->syncWithoutDetaching([$r->id]);

        return $u->fresh();
    }

    private function wfh(User $u, string $date): void
    {
        DB::table('wfh_attendances')->insert(['user_id' => $u->id, 'date' => $date, 'time_in' => "$date 08:00:00", 'time_out' => "$date 17:00:00", 'ip_address' => '10.9.8.7', 'latitude' => 8.95, 'longitude' => 125.5, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function punch(User $u, string $date, string $status = 'verified'): void
    {
        DB::table('online_time_punches')->insert(['user_id' => $u->id, 'work_date' => $date, 'punch_type' => 'time_in_am', 'attempt_number' => 1, 'punched_at' => "$date 07:55:00", 'match_status' => $status, 'ip_address' => '10.1.1.1', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rows(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table')['rows'] ?? [];
    }

    public function test_wfh_monitoring_follows_the_role_scope_and_never_shows_location_or_ip(): void
    {
        $admin = $this->person('Admin Person', $this->other, 'Administrator');
        $chief = $this->person('Chief Person', $this->cid, 'DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->other);
        $this->wfh($a, '2026-11-05');
        $this->wfh($b, '2026-11-05');

        $all = app(GetWfhMonitoringTool::class)->execute($admin, ['month' => '2026-11']);
        $this->assertCount(2, $this->rows($all));

        $mine = app(GetWfhMonitoringTool::class)->execute($chief, ['month' => '2026-11']);
        $this->assertStringContainsString('Ana Reyes', json_encode($mine));
        $this->assertStringNotContainsString('Ben Cruz', json_encode($mine));
        $this->assertStringNotContainsString('10.9.8.7', json_encode($all));
        $this->assertStringNotContainsString('8.95', json_encode($all));
    }

    public function test_wfh_can_narrow_to_one_person_and_a_bad_month_is_refused(): void
    {
        $admin = $this->person('Admin Person', $this->other, 'Administrator');
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->other);
        $this->wfh($a, '2026-11-05');
        $this->wfh($b, '2026-11-06');

        $out = app(GetWfhMonitoringTool::class)->execute($admin, ['month' => '2026-11', 'employee' => 'Cruz Ben']);
        $this->assertCount(1, $this->rows($out));
        $this->assertArrayHasKey('error', app(GetWfhMonitoringTool::class)->execute($admin, ['month' => 'bad']));
    }

    public function test_online_punch_monitoring_filters_by_status_and_hides_network_details(): void
    {
        $admin = $this->person('Admin Person', $this->other, 'Administrator');
        $a = $this->person('Ana Reyes', $this->cid);
        $this->punch($a, '2026-11-05', 'verified');
        $this->punch($a, '2026-11-06', 'rejected');

        $all = app(GetOnlinePunchMonitoringTool::class)->execute($admin, ['month' => '2026-11']);
        $failed = app(GetOnlinePunchMonitoringTool::class)->execute($admin, ['month' => '2026-11', 'status' => 'rejected']);

        $this->assertCount(2, $this->rows($all));
        $this->assertCount(1, $this->rows($failed));
        $this->assertStringNotContainsString('10.1.1.1', json_encode($all));
        $this->assertSame(1, $all['by_status']['rejected']);
    }

    public function test_the_tools_are_offered_only_with_their_monitor_permissions(): void
    {
        $wfh = $this->person('W', $this->cid, 'WfhMon', ['wfh.monitor']);
        $punch = $this->person('P', $this->cid, 'PunchMon', ['hr.online-punch.monitor']);
        $registry = app(DynaToolRegistry::class);

        $this->assertContains('get_wfh_monitoring', $registry->forUser($wfh)->toolNames());
        $this->assertNotContains('get_online_punch_monitoring', $registry->forUser($wfh)->toolNames());
        $this->assertContains('get_online_punch_monitoring', $registry->forUser($punch)->toolNames());
    }
}
