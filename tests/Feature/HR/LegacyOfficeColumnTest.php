<?php

namespace Tests\Feature\HR;

use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\SnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * users still has an old text column `office`. Eloquent returns a column before a relation of the same name, so
 * $user->office was that text and ->name on it threw ("Attempt to read property name on string"): the Service Record
 * page returned a 500 for every employee who still had the old text filled in (100 active staff on prod).
 */
class LegacyOfficeColumnTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        $role = Role::firstOrCreate(['name' => 'Service Record HR']);
        foreach (['hr.service-records.view', 'hr.service-records.manage'] as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id]);
        }
        $u = User::factory()->create();
        $u->roles()->attach($role);

        return $u;
    }

    public function test_the_service_record_page_opens_for_an_employee_who_still_has_the_old_office_text(): void
    {
        Storage::fake('s3');
        $office = Office::create(['name' => 'Records Section']);
        $employee = User::factory()->create(['office' => 'Records (old text)', 'office_id' => $office->id]);

        $this->actingAs($this->hr())->get(route('hr.service-records.show', $employee))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('employee.office', 'Records Section'));
    }

    public function test_the_page_still_works_without_any_office(): void
    {
        Storage::fake('s3');
        $employee = User::factory()->create(['office' => 'Records (old text)', 'office_id' => null]);

        $this->actingAs($this->hr())->get(route('hr.service-records.show', $employee))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('employee.office', null));
    }

    public function test_the_relation_helper_reads_the_office_row_not_the_old_text(): void
    {
        $office = Office::create(['name' => 'Records Section']);
        $user = User::factory()->create(['office' => 'Records (old text)', 'office_id' => $office->id]);

        $this->assertSame('Records Section', $user->officeName());
        $this->assertNull(User::factory()->create(['office' => 'Old text', 'office_id' => null])->officeName());
    }

    public function test_the_approval_snapshot_does_not_break_on_the_old_text(): void
    {
        $office = Office::create(['name' => 'Records Section']);
        $user = User::factory()->create(['office' => 'Records (old text)', 'office_id' => $office->id]);

        $snapshot = app(SnapshotService::class)->resolveUser($user);

        $this->assertSame('Records Section', $snapshot['office_snapshot']);
    }
}
