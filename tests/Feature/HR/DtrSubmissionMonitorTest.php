<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DtrSubmissionMonitor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DtrSubmissionMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function emp(string $cat, array $over = []): User
    {
        return User::factory()->create($over + ['emp_category' => $cat, 'status' => 'active']);
    }

    private function viewer(string $perm): User
    {
        $p = Permission::firstOrCreate(['name' => $perm], ['module' => 'DTR', 'description' => $perm]);
        $role = Role::create(['name' => 'V_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u = User::factory()->create();
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function stateAt(string $now, User $employee, ?User $viewer = null): array
    {
        $rows = app(DtrSubmissionMonitor::class)->rows($viewer ?? $this->viewer('hr.dtr.view'), null, Carbon::parse($now));

        return $rows->firstWhere('user_id', $employee->id);
    }

    public function test_plantilla_states_around_the_due_date(): void
    {
        $e = $this->emp('Plantilla Non-Teaching'); // Nov period, due 2026-12-05

        $this->assertSame('not_due', $this->stateAt('2026-12-02', $e)['state']);
        $this->assertSame('due', $this->stateAt('2026-12-03', $e)['state']);
        $this->assertSame('due', $this->stateAt('2026-12-05', $e)['state']);

        $late = $this->stateAt('2026-12-08', $e);
        $this->assertSame('overdue', $late['state']);
        $this->assertSame(3, $late['days_overdue']);
        $this->assertSame('2026-12-05', $late['due_date']);
    }

    public function test_submitted_approved_returned_and_locked_states(): void
    {
        $sub = $this->emp('Plantilla Teaching');
        $app = $this->emp('Plantilla Non-Teaching');
        $ret = $this->emp('COS Teaching');
        $lck = $this->emp('COS Non Teaching');
        $mk = fn (User $u, string $g, string $st, array $o = []) => DtrSubmission::create($o + [
            'user_id' => $u->id, 'group' => $g, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'status' => $st,
        ]);
        $mk($sub, 'plantilla', 'submitted');
        $mk($app, 'plantilla', 'approved');
        $mk($ret, 'non_plantilla', 'returned');
        $mk($lck, 'non_plantilla', 'open', ['locked_at' => now()]);

        $this->assertSame('submitted', $this->stateAt('2026-12-02', $sub)['state']);
        $this->assertTrue($this->stateAt('2026-12-02', $sub)['pending_review']);
        $this->assertSame('approved', $this->stateAt('2026-12-02', $app)['state']);
        $this->assertSame('returned', $this->stateAt('2026-12-02', $ret)['state']);
        $row = $this->stateAt('2026-12-02', $lck);
        $this->assertSame('locked', $row['state']);
        $this->assertTrue($row['locked']);
    }

    public function test_division_chief_sees_only_their_division(): void
    {
        $chief = User::factory()->create();
        $mine = Division::factory()->create(['division_chief_id' => $chief->id]);
        $other = Division::factory()->create();
        $inside = $this->emp('Plantilla Non-Teaching', ['division_id' => $mine->id]);
        $outside = $this->emp('Plantilla Non-Teaching', ['division_id' => $other->id]);

        $ids = app(DtrSubmissionMonitor::class)->rows($chief, null, Carbon::parse('2026-12-02'))->pluck('user_id');

        $this->assertTrue($ids->contains($inside->id));
        $this->assertFalse($ids->contains($outside->id));
    }

    public function test_academic_unit_head_sees_only_teaching_staff_of_their_unit(): void
    {
        $head = User::factory()->create();
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
        $teacher = $this->emp('Plantilla Teaching', ['academic_unit_id' => $unit->id]);
        $staff = $this->emp('Plantilla Non-Teaching', ['academic_unit_id' => $unit->id]);

        $ids = app(DtrSubmissionMonitor::class)->rows($head, null, Carbon::parse('2026-12-02'))->pluck('user_id');

        $this->assertTrue($ids->contains($teacher->id));
        $this->assertFalse($ids->contains($staff->id));
    }

    public function test_page_is_403_for_unrelated_user_and_manage_flag_follows_permission(): void
    {
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->emp('Plantilla Non-Teaching');
        $random = User::factory()->create();
        $this->actingAs($random)->get(route('hr.dtr-submissions.index'))->assertForbidden();

        $chief = User::factory()->create();
        Division::factory()->create(['division_chief_id' => $chief->id]);
        $this->actingAs($chief)->get(route('hr.dtr-submissions.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->component('HR/DTR/Submissions')->where('canManage', false));

        $hr = $this->viewer('hr.dtr.view');
        $this->actingAs($hr)->get(route('hr.dtr-submissions.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false)->has('rows', 1));
    }
}
