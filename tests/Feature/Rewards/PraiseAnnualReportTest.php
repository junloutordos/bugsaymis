<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PraiseAnnualReportTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_hr_can_generate_and_download_the_annual_report(): void
    {
        Storage::fake('s3');
        $viewer = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'ANNUAL-REPORT-TEST', 'name' => 'Teaching']);
        PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_AWARDED,
        ]);

        $response = $this->actingAs($viewer)->get(route('rewards.reports.annual', ['year' => 2026]));

        $response->assertRedirect();
    }
}
