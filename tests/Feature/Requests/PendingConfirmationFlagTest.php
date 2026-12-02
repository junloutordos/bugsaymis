<?php

namespace Tests\Feature\Requests;

use App\Models\FacilityRequest;
use App\Models\ITJobRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The "rate your last request first" gate must be computed server-side, so it
 * holds regardless of pagination, search, or the Mine/All scope.
 */
class PendingConfirmationFlagTest extends TestCase
{
    use RefreshDatabase;

    private function facility(User $u, string $status): FacilityRequest
    {
        return FacilityRequest::create(['requestor_id' => $u->id, 'activity' => 'A', 'status' => $status, 'date_filed' => now()]);
    }

    private function service(User $u, string $status): ServiceRequest
    {
        return ServiceRequest::create(['requestor_id' => $u->id, 'service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'T', 'status' => $status]);
    }

    private function itjr(User $u, string $status): ITJobRequest
    {
        return ITJobRequest::create(['itjr_no' => 'ITJR-'.uniqid(), 'user_id' => $u->id, 'category' => 'Hardware', 'title' => 'T', 'description' => 'D', 'status' => $status, 'divisionchief_id' => User::factory()->create()->id]);
    }

    private function flag(User $u, string $route): bool
    {
        $flag = null;
        $this->actingAs($u)->get(route($route))->assertOk()
            ->assertInertia(function (Assert $page) use (&$flag) {
                $flag = $page->toArray()['props']['hasPendingConfirmation'];
            });

        return $flag;
    }

    public function test_facility_flag_true_only_for_own_approved_request(): void
    {
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->assertFalse($this->flag($me, 'facility-requests.index'));

        $this->facility($other, 'Approved');
        $this->assertFalse($this->flag($me, 'facility-requests.index'));

        $this->facility($me, 'Approved');
        $this->assertTrue($this->flag($me, 'facility-requests.index'));
    }

    public function test_facility_flag_ignores_pagination_and_search(): void
    {
        $me = User::factory()->create();
        $this->facility($me, 'Approved');
        for ($i = 0; $i < 20; $i++) {
            $this->facility($me, 'Pending');
        }
        $this->actingAs($me)->get(route('facility-requests.index', ['search' => 'zzz-no-match']))
            ->assertInertia(fn (Assert $p) => $p->where('hasPendingConfirmation', true));
    }

    public function test_service_flag_true_only_for_own_approved_request(): void
    {
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->assertFalse($this->flag($me, 'service-requests.index'));

        $this->service($other, 'Approved');
        $this->assertFalse($this->flag($me, 'service-requests.index'));

        $this->service($me, 'Approved');
        $this->assertTrue($this->flag($me, 'service-requests.index'));
    }

    public function test_itjr_flag_true_only_for_own_acted_by_mis_request(): void
    {
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->assertFalse($this->flag($me, 'jobrequests.index'));

        $this->itjr($other, 'Acted by MIS');
        $this->assertFalse($this->flag($me, 'jobrequests.index'));

        $this->itjr($me, 'Acted by MIS');
        $this->assertTrue($this->flag($me, 'jobrequests.index'));
    }

    public function test_itjr_flag_false_for_admin_even_with_own_acted_request(): void
    {
        $admin = User::factory()->create();
        $role = Role::create(['name' => 'ITJR Admin '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'it.requests.manage'], ['module' => 'IT', 'description' => 'it.requests.manage']));
        $admin->roles()->attach($role);
        $this->itjr($admin, 'Acted by MIS');

        $this->assertFalse($this->flag($admin, 'jobrequests.index'));
    }
}
