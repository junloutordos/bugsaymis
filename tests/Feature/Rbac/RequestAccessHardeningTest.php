<?php

namespace Tests\Feature\Rbac;

use App\Models\FacilityRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Work-request edit/delete guards, self-approval via signed links, and own-requests-only visibility. */
class RequestAccessHardeningTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private const ROLE_PERMS = [
        'GSU Head' => ['facilities.view', 'facilities.manage', 'vehicles.view', 'vehicles.manage'],
        'OCD'      => ['facilities.view', 'facilities.dc-approve', 'vehicles.view', 'vehicles.dc-approve', 'vehicles.manage'],
    ];

    private function userWith(array $roles = []): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach (self::ROLE_PERMS[$name] ?? [] as $perm) {
                $role->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $perm], ['module' => 'GSU', 'description' => $perm]));
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    private function workRequest(User $requester, array $attrs = []): WorkRequest
    {
        return WorkRequest::create($attrs + ['issue' => 'Leak', 'description' => 'x', 'priority' => 'Low', 'status' => 'Pending', 'requester_id' => $requester->id]);
    }

    public function test_ordinary_employee_cannot_edit_or_delete_any_work_request_even_their_own(): void
    {
        $owner = $this->userWith();
        $other = $this->userWith();
        $wr = $this->workRequest($owner);

        foreach ([$other, $owner] as $actor) {
            $this->actingAs($actor)->put(route('work-requests.update', $wr->id), ['issue' => 'Hacked', 'status' => 'Completed'])->assertForbidden();
            $this->actingAs($actor)->delete(route('work-requests.destroy', $wr->id))->assertForbidden();
        }
        $this->assertSame('Leak', $wr->fresh()->issue);
        $this->assertSame('Pending', $wr->fresh()->status);
    }

    public function test_gsu_head_can_edit_but_cannot_force_status_or_delete(): void
    {
        $gsu = $this->userWith(['GSU Head']);
        $wr = $this->workRequest($this->userWith());

        $this->actingAs($gsu)->put(route('work-requests.update', $wr->id), ['issue' => 'Leak (rechecked)', 'status' => 'Completed']);

        $this->assertSame('Leak (rechecked)', $wr->fresh()->issue);
        $this->assertSame('Pending', $wr->fresh()->status, 'status is not editable by a GSU Head');
        $this->actingAs($gsu)->delete(route('work-requests.destroy', $wr->id))->assertForbidden();
        $this->assertDatabaseHas('work_requests', ['id' => $wr->id]);
    }

    public function test_administrator_can_delete_a_work_request(): void
    {
        $admin = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $wr = $this->workRequest($this->userWith());

        $this->actingAs($admin->fresh())->delete(route('work-requests.destroy', $wr->id))->assertRedirect();
        $this->assertDatabaseMissing('work_requests', ['id' => $wr->id]);
    }

    /** @dataProvider approverLinks */
    public function test_signed_approver_link_naming_the_requester_is_refused_on_their_own_vehicle_request(string $route, string $param): void
    {
        $requester = $this->userWith(['OCD']);
        $vr = VehicleRequest::create([
            'requestor_id' => $requester->id, 'vehicle_type' => 'Van', 'purpose' => 'x',
            'date_needed' => now()->addDay()->toDateString(), 'status' => 'Pending',
        ]);
        $link = URL::signedRoute($route, ['vehicleRequest' => $vr->id, $param => $requester->id], now()->addDay());

        // The URL segment names the approver: a link addressed to the requester must not work on their own request,
        // whoever opens it.
        $this->actingAs($this->userWith(['OCD']))->get($link)->assertRedirect(route('approvals.inbox'));
        $this->assertSame('Pending', $vr->fresh()->status);
    }

    public static function approverLinks(): array
    {
        return [
            'ocd' => ['vehicle-requests.ocd.approve', 'ocd'],
            'fad' => ['vehicle-requests.fad.approve', 'fad'],
        ];
    }

    public function test_ordinary_users_only_see_their_own_requests_in_every_module(): void
    {
        $me = $this->userWith();
        $other = $this->userWith();

        $this->workRequest($me, ['issue' => 'MINE-W']);
        $this->workRequest($other, ['issue' => 'THEIRS-W']);
        ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'MINE-S', 'status' => 'Pending', 'requestor_id' => $me->id]);
        ServiceRequest::create(['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'THEIRS-S', 'status' => 'Pending', 'requestor_id' => $other->id]);
        VehicleRequest::create(['requestor_id' => $me->id, 'vehicle_type' => 'Van', 'purpose' => 'MINE-V', 'date_needed' => now()->addDay()->toDateString(), 'status' => 'Pending']);
        VehicleRequest::create(['requestor_id' => $other->id, 'vehicle_type' => 'Van', 'purpose' => 'THEIRS-V', 'date_needed' => now()->addDay()->toDateString(), 'status' => 'Pending']);

        foreach (['work-requests.index' => 'THEIRS-W', 'service-requests.index' => 'THEIRS-S', 'vehicle-requests.index' => 'THEIRS-V'] as $name => $foreign) {
            // scope=all must not widen the view for someone without a view-all role
            $body = $this->actingAs($me)->get(route($name, ['scope' => 'all']))->assertOk()->getContent();
            $this->assertStringNotContainsString($foreign, $body, "{$name} leaked another user's request");
        }
        $this->assertStringContainsString('MINE-W', $this->actingAs($me)->get(route('work-requests.index'))->getContent());
    }
}
