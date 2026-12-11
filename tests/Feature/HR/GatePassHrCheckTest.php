<?php

namespace Tests\Feature\HR;

use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\HR\GatePassPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QMS 4.10 steps 5-6: HR checks the time of departure and return and files the copy. */
class GatePassHrCheckTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        $user = User::factory()->create(['badge_id' => (string) random_int(100000, 999999)]);
        $role = Role::firstOrCreate(['name' => 'HR Role']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'hr.gatepass.approve'], ['module' => 'HR', 'description' => 'x'])->id]);
        $user->roles()->attach($role);

        return $user;
    }

    private function pass(string $status = 'Approved'): GatePass
    {
        $owner = User::factory()->create(['badge_id' => (string) random_int(100000, 999999)]);

        return GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $owner->badge_id,
            'gatepass_type' => 'Personal', 'gatepass_timeout' => '08:00', 'gatepass_timein' => '12:00',
            'gatepass_date' => now()->toDateString(), 'destination' => 'Bank', 'purpose' => 'Errand',
            'date_time_approved' => '', 'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '',
            'status' => $status, 'form_rev' => 'rev2',
        ]);
    }

    public function test_recording_both_actual_times_stamps_who_checked_and_when(): void
    {
        $this->mock(DTRService::class)->shouldReceive('applyGatepassToDate')->once();
        $hr = $this->hr();
        $gp = $this->pass();

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05', 'actual_timein' => '11:50'])->assertOk();

        $gp->refresh();
        $this->assertSame('08:05', $gp->actual_timeout);
        $this->assertSame($hr->id, (int) $gp->hr_checked_by);
        $this->assertNotNull($gp->hr_checked_at);
    }

    public function test_the_departure_time_alone_is_enough_to_mark_it_checked(): void
    {
        $this->mock(DTRService::class)->shouldReceive('applyGatepassToDate')->once();
        $hr = $this->hr();
        $gp = $this->pass();

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05'])->assertOk();

        $gp->refresh();
        $this->assertSame('08:05', $gp->actual_timeout);
        $this->assertSame($hr->id, (int) $gp->hr_checked_by);
        $this->assertNotNull($gp->hr_checked_at);
    }

    public function test_a_pass_that_is_not_finally_approved_is_never_marked_checked(): void
    {
        $hr = $this->hr();
        $gp = $this->pass('Pending');

        $this->actingAs($hr)->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05', 'actual_timein' => '11:50'])->assertOk();

        $this->assertNull($gp->fresh()->hr_checked_at);
    }

    public function test_an_ordinary_employee_cannot_record_actual_times(): void
    {
        $gp = $this->pass();

        $this->actingAs(User::factory()->create())->putJson(route('gatepass.update', $gp->id), ['actual_timeout' => '08:05', 'actual_timein' => '11:50'])->assertForbidden();
        $this->assertNull($gp->fresh()->hr_checked_at);
    }

    public function test_the_presenter_shows_the_hr_check(): void
    {
        $hr = $this->hr();
        $row = (object) ['id' => 1, 'status' => 'Approved', 'gatepass_date' => '2026-12-01', 'hr_checked_at' => '2026-12-01 13:00:00', 'hr_checked_by_name' => $hr->name];

        $g = GatePassPresenter::present($row);

        $this->assertNotNull($g['hr_checked_label']);
        $this->assertSame($hr->name, $g['hr_checked_by']);
    }
}
