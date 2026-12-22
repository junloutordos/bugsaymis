<?php

namespace Tests\Feature\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2WorkflowService as Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PMT approve, PMT return and Director sign share the `ipcr.v2.approve` permission with the Division Chief's own
 * actions, so the permission alone must not be enough.
 */
class PmtActionRoleTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;
    use RefreshDatabase;

    private function approver(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->permissions()->syncWithoutDetaching(
            collect(['ipcr.v2.view', 'ipcr.v2.approve'])
                ->map(fn ($name) => Permission::firstOrCreate(['name' => $name], ['module' => 'IPCR V2', 'description' => 'x'])->id)
                ->all()
        );
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function record(string $status): IpcrV2Record
    {
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);

        return IpcrV2Record::create(['user_id' => User::factory()->create()->id, 'rating_period_id' => $period->id, 'status' => $status]);
    }

    public static function actions(): array
    {
        return [
            'approve' => ['pmt-ipcr-v2.approve', Workflow::STATUS_SUBMITTED_PMT, Workflow::STATUS_PMT_APPROVED],
            'return' => ['pmt-ipcr-v2.return', Workflow::STATUS_SUBMITTED_PMT, Workflow::STATUS_PMT_RETURNED],
            'director sign' => ['pmt-ipcr-v2.directorSign', Workflow::STATUS_PMT_APPROVED, Workflow::STATUS_DIRECTOR_SIGNED],
        ];
    }

    #[DataProvider('actions')]
    public function test_a_division_chief_is_refused(string $route, string $from, string $to): void
    {
        $record = $this->record($from);

        $this->actingAs($this->approver('DivisionChief'))->post(route($route, $record->id), ['remarks' => 'x'])->assertForbidden();

        $this->assertSame($from, $record->fresh()->status);
    }

    #[DataProvider('actions')]
    public function test_pmt_campus_director_and_administrator_are_allowed(string $route, string $from, string $to): void
    {
        foreach (['PMT', 'OCD', 'Administrator'] as $role) {
            $record = $this->record($from);

            $this->actingAs($this->approver($role))->post(route($route, $record->id), ['remarks' => 'x'])->assertRedirect();

            $this->assertSame($to, $record->fresh()->status, $role);
        }
    }
}
