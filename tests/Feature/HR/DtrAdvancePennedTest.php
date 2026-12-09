<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ERR-2026-0223/0224/0225: inline Advance Entry save was rejected as "must match H:i". */
class DtrAdvancePennedTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cos(): User
    {
        $u = User::factory()->create(['emp_category' => 'COS Non Teaching', 'status' => 'active']);
        $p = Permission::firstOrCreate(['name' => 'dtr.view_own'], ['module' => 'DTR', 'description' => 'dtr.view_own']);
        $role = Role::create(['name' => 'R_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function advance(User $u): DtrRecord
    {
        return DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-12-10', 'is_advance' => true,
            'hours_worked' => 0, 'attendance_status' => 'present',
        ]);
    }

    public function test_hh_mm_is_accepted_and_stored_with_seconds(): void
    {
        Carbon::setTestNow('2026-12-09 09:00:00');
        $u = $this->cos();
        $r = $this->advance($u);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $r->id), [
            'penned_time_in_am' => '08:00', 'penned_time_out_am' => '12:00',
            'penned_time_in_pm' => '13:00', 'penned_time_out_pm' => '17:00',
        ])->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame('08:00:00', $r->penned_time_in_am);
        $this->assertSame('17:00:00', $r->penned_time_out_pm);
    }

    public function test_hh_mm_ss_from_the_inline_advance_row_is_accepted_and_not_double_suffixed(): void
    {
        Carbon::setTestNow('2026-12-09 09:00:00');
        $u = $this->cos();
        $r = $this->advance($u);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $r->id), [
            'penned_time_in_am' => '08:00:00', 'penned_time_out_am' => '12:00:00',
            'penned_time_in_pm' => '13:00:00', 'penned_time_out_pm' => '17:00:00',
        ])->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame('08:00:00', $r->penned_time_in_am);
        $this->assertSame('17:00:00', $r->penned_time_out_pm);
    }

    public function test_garbage_time_is_still_rejected(): void
    {
        Carbon::setTestNow('2026-12-09 09:00:00');
        $u = $this->cos();
        $r = $this->advance($u);

        $this->actingAs($u)->patch(route('hr.my-dtr.penned', $r->id), [
            'penned_time_in_am' => '8am',
        ])->assertSessionHasErrors('penned_time_in_am');
    }
}
