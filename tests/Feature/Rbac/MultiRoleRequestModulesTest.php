<?php

namespace Tests\Feature\Rbac;

use App\Models\Division;
use App\Models\FacilityRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A person holding several approver roles at once (Division Chief + FAD Chief +
 * GSU Head + Staff) must still be able to file and see THEIR OWN requests, and
 * must never be able to approve those requests themselves.
 */
class MultiRoleRequestModulesTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private const ROLE_PERMS = [
        'Staff'         => ['facilities.view', 'facilities.create', 'vehicles.view', 'vehicles.create'],
        'DivisionChief' => ['facilities.view', 'facilities.create', 'facilities.dc-approve', 'vehicles.view', 'vehicles.create', 'vehicles.dc-approve'],
        'FAD Chief'     => ['facilities.view', 'facilities.fad-approve'],
        'GSU Head'      => ['facilities.view', 'facilities.manage', 'vehicles.view', 'vehicles.manage'],
        'OCD'           => ['facilities.view', 'facilities.dc-approve', 'vehicles.view', 'vehicles.dc-approve', 'vehicles.manage'],
    ];

    private function role(string $name): Role
    {
        $role = Role::firstOrCreate(['name' => $name]);
        foreach (self::ROLE_PERMS[$name] ?? [] as $perm) {
            $role->permissions()->syncWithoutDetaching(
                Permission::firstOrCreate(['name' => $perm], ['module' => 'GSU', 'description' => $perm])
            );
        }

        return $role;
    }

    private function userWith(array $roles, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['account_type' => 'employee', 'status' => 'active']);
        foreach ($roles as $r) {
            $user->roles()->attach($this->role($r));
        }

        return $user->fresh();
    }

    /** A user with NO roles at all — still an active employee. */
    public function test_active_employee_without_any_role_can_file_and_open_request_pages(): void
    {
        $user = $this->userWith([]);

        foreach (['service-requests.index', 'facility-requests.index', 'vehicle-requests.index'] as $name) {
            $this->actingAs($user)->get(route($name))->assertOk();
        }
        $this->assertTrue($user->hasPermission('facilities.create'));
        $this->assertTrue($user->hasPermission('vehicles.create'));
        $this->assertFalse($user->hasPermission('facilities.dc-approve'), 'self-service never grants approval');
    }

    public function test_inactive_user_does_not_get_self_service(): void
    {
        $user = $this->userWith([], ['status' => 'inactive']);

        $this->assertFalse($user->hasPermission('facilities.create'));
    }

    public function test_mobile_app_accounts_do_not_get_self_service(): void
    {
        $parent = $this->userWith([], ['account_type' => 'parent']);

        $this->assertFalse($parent->hasPermission('facilities.create'));
    }

    public function test_multi_role_approver_keeps_filing_ability_on_every_request_page(): void
    {
        $user = $this->userWith(['DivisionChief', 'FAD Chief', 'GSU Head', 'Staff']);

        foreach (['service' => 'service-requests.index', 'facility' => 'facility-requests.index', 'vehicle' => 'vehicle-requests.index'] as $module => $name) {
            $this->actingAs($user)->get(route($name))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('can.file', true)
                    ->where('can.viewAll', true));
        }
    }

    public function test_multi_role_user_sees_only_own_requests_in_mine_scope_and_all_in_all_scope(): void
    {
        $user  = $this->userWith(['DivisionChief', 'FAD Chief', 'GSU Head', 'Staff']);
        $other = $this->userWith(['Staff']);

        ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'mine', 'status' => 'Pending', 'requestor_id' => $user->id]);
        ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'theirs', 'status' => 'Pending', 'requestor_id' => $other->id]);

        $this->actingAs($user)->get(route('service-requests.index', ['scope' => 'mine']))
            ->assertInertia(fn ($p) => $p->where('filters.scope', 'mine')->has('requests.data', 1));

        $this->actingAs($user)->get(route('service-requests.index'))
            ->assertInertia(fn ($p) => $p->where('filters.scope', 'all')->has('requests.data', 2));
    }

    public function test_plain_staff_cannot_widen_scope_to_all(): void
    {
        $staff = $this->userWith(['Staff']);
        $other = $this->userWith(['Staff']);
        ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'x', 'status' => 'Pending', 'requestor_id' => $other->id]);

        $this->actingAs($staff)->get(route('service-requests.index', ['scope' => 'all']))
            ->assertInertia(fn ($p) => $p->where('can.viewAll', false)->where('filters.scope', 'mine')->has('requests.data', 0));
    }

    public function test_multi_role_user_can_file_a_service_request(): void
    {
        $user = $this->userWith(['DivisionChief', 'FAD Chief', 'GSU Head', 'Staff']);

        $this->actingAs($user)->post(route('service-requests.store'), [
            'service_type' => 'Photocopying',
            'date_needed'  => now()->addDays(3)->toDateString(),
            'purposes'     => 'Exam papers',
        ])->assertRedirect();

        $this->assertDatabaseHas('service_requests', ['requestor_id' => $user->id, 'status' => 'Pending']);
    }

    public function test_multi_role_user_can_file_a_vehicle_request(): void
    {
        $user = $this->userWith(['DivisionChief', 'GSU Head', 'Staff']);
        $ocd  = $this->userWith(['OCD']);

        $this->actingAs($user)->post(route('vehicle-requests.store'), [
            'purpose'           => 'Site visit',
            'destination'       => 'Butuan',
            'date_needed'       => [now()->addDays(3)->toDateString()],
            'time_of_departure' => '08:00',
            'eta'               => '17:00',
            'vehicle_type'      => 'Van',
            'passengers'        => 3,
            'division_chief_id' => $user->id, // picking themselves
        ])->assertSessionDoesntHaveErrors();

        $vr = VehicleRequest::where('requestor_id', $user->id)->firstOrFail();
        $this->assertSame($ocd->id, (int) $vr->division_chief_id, 'self-selected approver escalates to the OCD');
    }

    // ── Self-approval ──────────────────────────────────────────────────────────

    public function test_division_chief_cannot_approve_own_vehicle_request(): void
    {
        $dc = $this->userWith(['DivisionChief', 'Staff']);
        $vr = VehicleRequest::factory()->create(['requestor_id' => $dc->id, 'division_chief_id' => $dc->id, 'status' => 'Pending']);

        $this->actingAs($dc)->post(route('vehicle-requests.approve.inapp', $vr->id))->assertSessionHas('error');

        $this->assertSame('Pending', $vr->fresh()->status);
    }

    public function test_administrator_also_cannot_approve_own_request(): void
    {
        $admin = $this->userWith(['Administrator']);
        $vr    = VehicleRequest::factory()->create(['requestor_id' => $admin->id, 'division_chief_id' => $admin->id, 'status' => 'Pending']);

        $this->actingAs($admin)->post(route('vehicle-requests.approve.inapp', $vr->id))->assertSessionHas('error');

        $this->assertSame('Pending', $vr->fresh()->status);
    }

    public function test_division_chief_cannot_approve_own_service_request(): void
    {
        $dc = $this->userWith(['DivisionChief', 'Staff']);
        $division = Division::create(['division_name' => 'D '.uniqid(), 'acronym' => 'D', 'division_chief_id' => $dc->id, 'status' => 'active']);
        $dc->update(['division_id' => $division->id]);
        $sr = ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'own', 'status' => 'Pending', 'requestor_id' => $dc->id]);

        $this->actingAs($dc)->post(route('service-requests.approve.inapp', $sr->id))->assertSessionHas('error');

        $this->assertSame('Pending', $sr->fresh()->status);
    }

    public function test_fad_chief_cannot_fad_approve_own_facility_request(): void
    {
        $fad = $this->userWith(['FAD Chief', 'Staff']);
        $fr  = FacilityRequest::create(['activity' => 'x', 'purpose' => 'x', 'date_start' => now()->addDays(5)->toDateString(), 'date_end' => now()->addDays(5)->toDateString(), 'status' => 'Pending FAD Approval', 'requestor_id' => $fad->id]);

        $this->actingAs($fad)->post(route('facility-requests.fad-action', $fr->id), ['action' => 'approve'])->assertSessionHas('error');

        $this->assertSame('Pending FAD Approval', $fr->fresh()->status);
    }

    public function test_dc_stage_of_a_chiefs_own_service_request_is_approvable_by_ocd(): void
    {
        $dc  = $this->userWith(['DivisionChief', 'Staff']);
        $ocd = $this->userWith(['OCD']);
        $division = Division::create(['division_name' => 'D '.uniqid(), 'acronym' => 'D', 'division_chief_id' => $dc->id, 'status' => 'active']);
        $dc->update(['division_id' => $division->id]);
        $sr = ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'own', 'status' => 'Pending', 'requestor_id' => $dc->id]);

        $this->actingAs($ocd)->post(route('service-requests.approve.inapp', $sr->id))->assertSessionHasNoErrors();

        $this->assertSame('Approved', $sr->fresh()->status);
    }

    public function test_work_request_filed_by_a_chief_is_assigned_to_ocd(): void
    {
        $dc  = $this->userWith(['DivisionChief', 'Staff']);
        $ocd = $this->userWith(['OCD']);
        $division = Division::create(['division_name' => 'D '.uniqid(), 'acronym' => 'D', 'division_chief_id' => $dc->id, 'status' => 'active']);
        $dc->update(['division_id' => $division->id]);

        $wr = WorkRequest::create(['issue' => 'Leak', 'description' => 'x', 'priority' => 'Low', 'status' => 'Pending', 'requester_id' => $dc->id, 'division_chief_id' => $dc->id]);

        $this->assertSame(
            $ocd->id,
            \App\Support\Rbac\RequestAccess::effectiveDivisionChiefId($dc, (int) $wr->division_chief_id)
        );
    }

    // ── Previously unguarded: service request edit/delete ─────────────────────

    public function test_user_cannot_delete_or_edit_someone_elses_service_request(): void
    {
        $owner = $this->userWith(['Staff']);
        $other = $this->userWith(['Staff', 'GSU Head']);
        $sr = ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'x', 'status' => 'Pending', 'requestor_id' => $owner->id]);

        $this->actingAs($other)->delete(route('service-requests.destroy', $sr->id))->assertForbidden();
        $this->actingAs($other)->put(route('service-requests.update', $sr->id), ['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString()])->assertForbidden();
        $this->assertDatabaseHas('service_requests', ['id' => $sr->id]);
    }

    public function test_owner_can_delete_own_pending_service_request_but_not_after_approval(): void
    {
        $owner = $this->userWith(['DivisionChief', 'Staff']);
        $pending  = ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'x', 'status' => 'Pending', 'requestor_id' => $owner->id]);
        $approved = ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'y', 'status' => 'Approved', 'requestor_id' => $owner->id]);

        $this->actingAs($owner)->delete(route('service-requests.destroy', $pending->id))->assertRedirect();
        $this->actingAs($owner)->delete(route('service-requests.destroy', $approved->id))->assertForbidden();

        $this->assertDatabaseMissing('service_requests', ['id' => $pending->id]);
        $this->assertDatabaseHas('service_requests', ['id' => $approved->id]);
    }

    // ── Deterministic primary role ────────────────────────────────────────────

    public function test_primary_role_is_deterministic_by_priority_not_pivot_order(): void
    {
        $user = $this->userWith(['Staff', 'GSU Head', 'DivisionChief', 'FAD Chief']);

        $this->assertSame('DivisionChief', $user->primaryRole()->name);
        $this->assertSame('DivisionChief', $user->getRoleName());
    }
}
