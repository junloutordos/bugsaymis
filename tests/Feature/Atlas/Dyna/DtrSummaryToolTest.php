<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\GetDtrSummaryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DtrSummaryToolTest extends TestCase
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

    private function dtr(User $u, string $date, string $status, int $late = 0, float $hours = 8): void
    {
        DB::table('dtr_records')->insert(['user_id' => $u->id, 'work_date' => $date, 'attendance_status' => $status, 'day_type' => 'regular', 'late_minutes' => $late, 'hours_worked' => $hours, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function rows(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table')['rows'] ?? [];
    }

    public function test_the_administrator_gets_a_monthly_summary_per_employee_for_the_campus(): void
    {
        $admin = $this->person('Admin Person', $this->other, 'Administrator');
        $a = $this->person('Ana Reyes', $this->cid);
        $b = $this->person('Ben Cruz', $this->other);
        $this->dtr($a, '2026-11-02', 'present', 15);
        $this->dtr($a, '2026-11-03', 'absent', 0, 0);
        $this->dtr($b, '2026-11-02', 'present');
        $this->dtr($b, '2026-10-30', 'absent', 0, 0); // another month

        $out = app(GetDtrSummaryTool::class)->execute($admin, ['month' => '2026-11']);

        $this->assertSame('the whole campus', $out['showing_for']);
        $this->assertSame('2026-11', $out['month']);
        $rows = collect($this->rows($out));
        $this->assertSame(1, $rows->firstWhere('name', 'Ana Reyes')['absent']);
        $this->assertSame(15, $rows->firstWhere('name', 'Ana Reyes')['late_min']);
        $this->assertSame(0, $rows->firstWhere('name', 'Ben Cruz')['absent']);
    }

    public function test_a_division_chief_sees_only_their_division(): void
    {
        $chief = $this->person('Chief Person', $this->cid, 'DivisionChief', ['hr.dtr.view']);
        $this->cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->person('Ana Reyes', $this->cid);
        $theirs = $this->person('Ben Cruz', $this->other);
        $this->dtr($mine, '2026-11-02', 'present');
        $this->dtr($theirs, '2026-11-02', 'present');

        $out = app(GetDtrSummaryTool::class)->execute($chief, ['month' => '2026-11']);

        $this->assertStringContainsString('Ana Reyes', json_encode($out));
        $this->assertStringNotContainsString('Ben Cruz', json_encode($out));
        $this->assertSame('CID', $out['showing_for']);
    }

    public function test_one_employee_returns_their_days_for_the_month(): void
    {
        $ocd = $this->person('OCD Person', $this->other, 'OCD');
        $a = $this->person('Ana Maria Reyes', $this->cid);
        $this->dtr($a, '2026-11-02', 'present', 10);
        $this->dtr($a, '2026-11-03', 'on_leave', 0, 0);

        $out = app(GetDtrSummaryTool::class)->execute($ocd, ['month' => '2026-11', 'employee' => 'Reyes, Ana']);

        $this->assertSame('Ana Maria Reyes', $out['employee']);
        $this->assertCount(2, $this->rows($out));
        $this->assertSame(1, $out['summary']['late_days']);
    }

    public function test_bad_months_and_unknown_people_are_handled_and_the_tool_is_gated_by_permission(): void
    {
        $ocd = $this->person('OCD Person', $this->other, 'OCD');
        $this->assertArrayHasKey('error', app(GetDtrSummaryTool::class)->execute($ocd, ['month' => 'november']));
        $this->assertArrayHasKey('note', app(GetDtrSummaryTool::class)->execute($ocd, ['employee' => 'Zzz Nobody']));

        $with = $this->person('Viewer', $this->cid, 'Viewer', ['hr.dtr.view']);
        $without = $this->person('Plain', $this->cid, 'Plain');
        $registry = app(DynaToolRegistry::class);
        $this->assertContains('get_dtr_summary', $registry->forUser($with)->toolNames());
        $this->assertNotContains('get_dtr_summary', $registry->forUser($without)->toolNames());
    }
}
