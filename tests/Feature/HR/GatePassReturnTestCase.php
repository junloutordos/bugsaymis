<?php

namespace Tests\Feature\HR;

use App\Models\GatePass;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\GatePassReturnSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shared fixtures for the gate pass returns tests. "Today" is Friday 2026-12-11. */
abstract class GatePassReturnTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00'));
    }

    protected function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'emp_category' => 'Plantilla Non-Teaching', 'status' => 'active', 'account_type' => 'employee',
            'badge_id' => (string) random_int(100000, 999999),
        ], $attrs));
    }

    protected function holder(string $permission, array $attrs = []): User
    {
        $user = $this->employee($attrs);
        $role = Role::firstOrCreate(['name' => 'Role for '.$permission]);
        $role->permissions()->syncWithoutDetaching([
            Permission::firstOrCreate(['name' => $permission], ['module' => 'HR', 'description' => 'x'])->id,
        ]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function hr(): User
    {
        return $this->holder('hr.gatepass.returns.manage');
    }

    protected function pass(User $user, string $date, array $attrs = []): GatePass
    {
        return GatePass::create(array_merge([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => (int) $user->badge_id, 'gatepass_type' => 'Personal',
            'gatepass_timeout' => '14:00', 'gatepass_timein' => '16:00', 'gatepass_date' => $date,
            'destination' => 'Town', 'purpose' => 'Errand', 'date_time_approved' => '',
            'actual_timeout' => '', 'actual_timein' => '', 'time_consumed' => '', 'status' => 'Approved',
        ], $attrs));
    }

    protected function blockOn(string $from = '2026-11-01'): void
    {
        app(GatePassReturnSettings::class)->save(['block_enabled' => true, 'tracking_from' => $from], $this->employee()->id);
    }
}
