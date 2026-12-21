<?php

namespace Tests\Feature\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The IPCR journey bar (all six role pages) reads the status history, the items and the sign date from `ipcr`. */
class IpcrV2JourneyPropsTest extends TestCase
{
    use RefreshDatabase;

    public static function showRoutes(): array
    {
        return [
            'employee' => ['employee-ipcr-v2.show'],
            'division chief' => ['division-chief-ipcr-v2.show'],
            'hr' => ['hr-ipcr-v2.show'],
            'pmt' => ['pmt-ipcr-v2.show'],
            'admin' => ['admin-ipcr-v2.show'],
        ];
    }

    /** @dataProvider showRoutes */
    public function test_every_role_page_carries_what_the_journey_bar_reads(string $route): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::create(['name' => 'Administrator'])->id);

        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $admin->id, 'rating_period_id' => $period->id]);
        $record->coreItems()->create(['label' => 'Core row', 'weight_percent' => 100]);

        $this->actingAs($admin)->get(route($route, $record->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('ipcr.status_logs')
                ->has('ipcr.core_items', 1)
                ->has('ipcr.support_items', 0)
                ->where('ipcr.status', 'New Target')
            );
    }

    public function test_the_unit_head_page_carries_what_the_journey_bar_reads(): void
    {
        $office = Office::create(['name' => 'Journey Office ' . uniqid()]);
        $head = User::factory()->create();
        $role = Role::create(['name' => 'Unit Head']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR V2', 'description' => 'x'])->id);
        $head->roles()->attach($role->id);
        $office->update(['unit_head' => $head->id]);
        $employee = User::factory()->create(['office_id' => $office->id]);

        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id, 'status' => 'Submitted to PMT']);
        $record->supportItems()->create(['label' => 'Support row']);

        $this->actingAs($head)->get(route('my-unit-ipcr-v2.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('ipcr.status_logs')
                ->has('ipcr.core_items', 0)
                ->has('ipcr.support_items', 1)
                ->where('ipcr.status', 'Submitted to PMT')
            );
    }
}
