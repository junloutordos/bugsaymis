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

    private function record(string $status, ?User $owner = null): IpcrV2Record
    {
        $period = IPCRRatingPeriod::firstOrCreate(['label' => 'x', 'year' => 2026, 'semester' => 1], ['status' => 'open']);

        return IpcrV2Record::create(['user_id' => ($owner ?? User::factory()->create())->id, 'rating_period_id' => $period->id, 'status' => $status]);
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

    public static function allowed(): array
    {
        $rows = [];
        foreach (self::actions() as $name => [$route, $from, $to]) {
            $roles = $name === 'director sign' ? ['OCD'] : ['PMT', 'OCD', 'Administrator'];
            foreach ($roles as $role) {
                $rows["{$name} by {$role}"] = [$role, $route, $from, $to];
            }
        }

        return $rows;
    }

    #[DataProvider('allowed')]
    public function test_the_right_role_is_allowed(string $role, string $route, string $from, string $to): void
    {
        $record = $this->record($from);

        $this->actingAs($this->approver($role))->post(route($route, $record->id), ['remarks' => 'x'])->assertRedirect();

        $this->assertSame($to, $record->fresh()->status);
    }

    public function test_only_the_campus_director_records_the_directors_signature(): void
    {
        foreach (['PMT', 'Administrator'] as $role) {
            $record = $this->record(Workflow::STATUS_PMT_APPROVED);

            $this->actingAs($this->approver($role))->post(route('pmt-ipcr-v2.directorSign', $record->id))->assertForbidden();

            $this->assertSame(Workflow::STATUS_PMT_APPROVED, $record->fresh()->status, $role);
        }
    }

    public function test_nobody_approves_their_own_ipcr(): void
    {
        foreach (['PMT', 'Administrator'] as $role) {
            $user = $this->approver($role);
            $record = $this->record(Workflow::STATUS_SUBMITTED_PMT, $user);

            $this->actingAs($user)->post(route('pmt-ipcr-v2.approve', $record->id))->assertForbidden();

            $this->assertSame(Workflow::STATUS_SUBMITTED_PMT, $record->fresh()->status, $role);
        }
    }

    public function test_the_campus_director_may_approve_and_sign_their_own_ipcr(): void
    {
        $director = $this->approver('OCD');
        $record = $this->record(Workflow::STATUS_SUBMITTED_PMT, $director);

        $this->actingAs($director)->post(route('pmt-ipcr-v2.approve', $record->id))->assertRedirect();
        $this->actingAs($director)->post(route('pmt-ipcr-v2.directorSign', $record->id))->assertRedirect();

        $this->assertSame(Workflow::STATUS_DIRECTOR_SIGNED, $record->fresh()->status);
    }

    public function test_the_page_is_told_which_buttons_to_offer(): void
    {
        $pmt = $this->approver('PMT');
        $own = $this->record(Workflow::STATUS_SUBMITTED_PMT, $pmt);
        $other = $this->record(Workflow::STATUS_SUBMITTED_PMT);

        $this->actingAs($pmt)->get(route('pmt-ipcr-v2.show', $own->id))
            ->assertInertia(fn ($page) => $page->where('canApprove', false)->where('canDirectorSign', false));
        $this->actingAs($pmt)->get(route('pmt-ipcr-v2.show', $other->id))
            ->assertInertia(fn ($page) => $page->where('canApprove', true)->where('canDirectorSign', false));
        $this->actingAs($this->approver('OCD'))->get(route('pmt-ipcr-v2.show', $other->id))
            ->assertInertia(fn ($page) => $page->where('canDirectorSign', true));
    }

    public function test_the_migration_gives_the_campus_director_role_the_approve_permission(): void
    {
        $role = Role::firstOrCreate(['name' => 'OCD']);
        $role->permissions()->detach();
        $migration = require database_path('migrations/2026_12_22_150000_grant_ipcr_v2_approve_to_ocd.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, $role->permissions()->where('name', 'ipcr.v2.approve')->count());
    }
}
