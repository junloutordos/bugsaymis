<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetAttendanceMonitoringTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceMonitoringToolTest extends TestCase
{
    use RefreshDatabase;

    private Division $cid;
    private Division $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->admin = Division::create(['division_name' => 'Admin Division', 'status' => 'active']);
        $this->travelTo(now()->setDate(2026, 11, 16)->setTime(10, 0));
    }

    private function person(string $name, ?Division $div, string $role = 'Staff', bool $monitor = true): User
    {
        static $n = 0;
        $n++;
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee', 'division_id' => $div?->id, 'badge_id' => 'B'.$n]);
        $r = Role::firstOrCreate(['name' => $role]);
        if ($monitor) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'hr.attendance.monitor'], ['module' => 'HR', 'description' => 'x'])->id]);
        }
        $u->roles()->syncWithoutDetaching([$r->id]);

        return $u->fresh();
    }

    private function dtr(User $u, string $status, string $date = '2026-11-16', int $late = 0): void
    {
        DB::table('dtr_records')->insert(['user_id' => $u->id, 'work_date' => $date, 'attendance_status' => $status, 'day_type' => 'regular', 'late_minutes' => $late, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rows(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table')['rows'] ?? [];
    }

    public function test_the_administrator_sees_the_campus_roster_with_counts_for_a_date(): void
    {
        $admin = $this->person('Admin Person', $this->admin, 'Administrator');
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->admin);
        $this->dtr($a, 'present');
        $this->dtr($b, 'on_leave');

        $out = app(GetAttendanceMonitoringTool::class)->execute($admin, []);

        $this->assertSame('2026-11-16', $out['date']);
        $this->assertSame('the whole campus', $out['showing_for']);
        $this->assertSame(1, $out['summary']['present']);
        $this->assertSame(1, $out['summary']['on_leave']);
        $this->assertGreaterThanOrEqual(2, count($this->rows($out)));
    }

    public function test_a_division_chief_is_locked_to_their_division_even_when_asking_for_another(): void
    {
        $chief = $this->person('Chief Person', $this->cid, 'DivisionChief');
        $this->cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->person('Ana Reyes', $this->cid);
        $theirs = $this->person('Ben Cruz', $this->admin);
        $this->dtr($mine, 'present');
        $this->dtr($theirs, 'absent');

        $out = app(GetAttendanceMonitoringTool::class)->execute($chief, ['division' => 'Admin Division']);

        $json = json_encode($out);
        $this->assertStringContainsString('Ana Reyes', $json);
        $this->assertStringNotContainsString('Ben Cruz', $json);
        $this->assertSame('CID', $out['showing_for']);
    }

    public function test_a_campus_viewer_can_narrow_to_a_division_a_person_and_a_status(): void
    {
        $ocd = $this->person('OCD Person', $this->admin, 'OCD');
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->admin);
        $this->dtr($a, 'present');
        $this->dtr($b, 'absent');

        $byDivision = app(GetAttendanceMonitoringTool::class)->execute($ocd, ['division' => 'CID']);
        $this->assertStringNotContainsString('Ben Cruz', json_encode($byDivision));

        $byPerson = app(GetAttendanceMonitoringTool::class)->execute($ocd, ['employee' => 'Cruz, Ben']);
        $this->assertCount(1, $this->rows($byPerson));

        $byStatus = app(GetAttendanceMonitoringTool::class)->execute($ocd, ['status' => 'absent']);
        $this->assertStringContainsString('Ben Cruz', json_encode($byStatus));
        $this->assertStringNotContainsString('Ana Reyes', json_encode($this->rows($byStatus)));
    }

    public function test_a_past_date_marks_people_without_a_record_absent(): void
    {
        $ocd = $this->person('OCD Person', $this->admin, 'OCD');
        $a = $this->person('Ana Reyes', $this->cid);

        $out = app(GetAttendanceMonitoringTool::class)->execute($ocd, ['date' => '2026-11-10']);

        $this->assertGreaterThanOrEqual(1, $out['summary']['absent']);
        $this->assertArrayHasKey('error', app(GetAttendanceMonitoringTool::class)->execute($ocd, ['date' => 'not a date']));
    }

    public function test_only_people_with_the_monitor_permission_are_offered_the_tool(): void
    {
        $with = $this->person('Monitor Person', $this->cid, 'Monitor', true);
        $without = $this->person('Plain Person', $this->cid, 'Plain', false);
        $registry = app(DynaToolRegistry::class);

        $this->assertContains('get_attendance_monitoring', $registry->forUser($with)->toolNames());
        $this->assertNotContains('get_attendance_monitoring', $registry->forUser($without)->toolNames());
    }
}
