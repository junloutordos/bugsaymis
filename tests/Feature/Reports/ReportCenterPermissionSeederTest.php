<?php

namespace Tests\Feature\Reports;

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\ReportCenterPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportCenterPermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_permissions_and_grants_roles_idempotently(): void
    {
        $hr = Role::create(['name' => 'HR']);
        $payroll = Role::create(['name' => 'Payroll Officer']);
        $chief = Role::create(['name' => 'DivisionChief']);

        $this->seed(ReportCenterPermissionSeeder::class);
        $this->seed(ReportCenterPermissionSeeder::class); // idempotent

        foreach (['reports.view', 'reports.export', 'reports.hr', 'reports.attendance', 'reports.leave', 'reports.payroll', 'reports.all-divisions'] as $name) {
            $this->assertSame(1, Permission::where('name', $name)->count(), $name);
        }

        $hrPerms = $hr->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.hr', $hrPerms);
        $this->assertContains('reports.all-divisions', $hrPerms);
        $this->assertNotContains('reports.payroll', $hrPerms);

        $payrollPerms = $payroll->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.payroll', $payrollPerms);
        $this->assertNotContains('reports.hr', $payrollPerms);

        $chiefPerms = $chief->fresh()->permissions->pluck('name')->all();
        $this->assertContains('reports.attendance', $chiefPerms);
        $this->assertNotContains('reports.all-divisions', $chiefPerms);
        $this->assertSame(count($chiefPerms), count(array_unique($chiefPerms)));
    }
}
