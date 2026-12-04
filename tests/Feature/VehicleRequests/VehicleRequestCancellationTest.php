<?php

namespace Tests\Feature\VehicleRequests;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VehicleRequestCancellationTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function grantVehiclesManage(User $user): void
    {
        $role = Role::create(['name' => 'VR Test '.uniqid()]);
        $permission = Permission::firstOrCreate(['name' => 'vehicles.manage'], ['module' => 'Vehicles', 'description' => 'vehicles.manage']);
        $role->permissions()->attach($permission);
        $user->roles()->attach($role);
    }

    public function test_requester_can_cancel_own_pending_request_without_reason(): void
    {
        $requester = User::factory()->create();
        $vr = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);

        $response = $this->actingAs($requester)->post(route('vehicle-requests.cancel', $vr->id));

        $response->assertSessionHas('success');
        $vr->refresh();
        $this->assertSame('Cancelled', $vr->status);
        $this->assertSame($requester->id, $vr->cancelled_by);
        $this->assertNotNull($vr->cancelled_at);
        $this->assertNull($vr->cancel_reason);
    }

    public function test_gsu_head_can_cancel_someone_elses_request_with_reason_and_notifies_requester(): void
    {
        Mail::fake();

        $requester = User::factory()->create(['email' => 'requester@example.com']);
        $gsu = User::factory()->create();
        $this->grantVehiclesManage($gsu);

        $vr = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'OCD Approved']);

        $response = $this->actingAs($gsu)->post(route('vehicle-requests.cancel', $vr->id), [
            'cancel_reason' => 'Trip postponed indefinitely.',
        ]);

        $response->assertSessionHas('success');
        $vr->refresh();
        $this->assertSame('Cancelled', $vr->status);
        $this->assertSame($gsu->id, $vr->cancelled_by);
        $this->assertSame('Trip postponed indefinitely.', $vr->cancel_reason);

        Mail::assertQueued(\App\Mail\VehicleRequestStatusMail::class);
    }

    public function test_gsu_head_cancelling_someone_elses_request_requires_a_reason(): void
    {
        $requester = User::factory()->create();
        $gsu = User::factory()->create();
        $this->grantVehiclesManage($gsu);

        $vr = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);

        $response = $this->actingAs($gsu)->post(route('vehicle-requests.cancel', $vr->id));

        $response->assertSessionHasErrors('cancel_reason');
        $this->assertSame('Pending', $vr->fresh()->status);
    }

    public function test_unrelated_user_cannot_cancel_someone_elses_request(): void
    {
        $requester = User::factory()->create();
        $stranger = User::factory()->create();

        $vr = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Pending']);

        $response = $this->actingAs($stranger)->post(route('vehicle-requests.cancel', $vr->id), [
            'cancel_reason' => 'Not my request.',
        ]);

        $response->assertForbidden();
        $this->assertSame('Pending', $vr->fresh()->status);
    }

    public function test_cannot_cancel_an_already_cancelled_or_declined_request(): void
    {
        $requester = User::factory()->create();
        $vr = VehicleRequest::factory()->create(['requestor_id' => $requester->id, 'status' => 'Declined']);

        $response = $this->actingAs($requester)->post(route('vehicle-requests.cancel', $vr->id));

        $response->assertSessionHas('error');
        $this->assertSame('Declined', $vr->fresh()->status);
    }

    public function test_cancelling_a_request_frees_the_vehicle_for_the_same_date(): void
    {
        $requester = User::factory()->create();
        $other = User::factory()->create();

        $vr = VehicleRequest::factory()->create([
            'requestor_id'       => $requester->id,
            'status'             => 'Pending',
            'vehicle_type'       => 'Van',
            'date_needed'        => '2027-05-01',
            'time_of_departure'  => '08:00',
            'eta'                => '17:00',
        ]);

        // Cancel the first booking.
        $this->actingAs($requester)->post(route('vehicle-requests.cancel', $vr->id))->assertSessionHas('success');

        // A second request for the same vehicle/date/time should no longer conflict.
        $response = $this->actingAs($other)->post(route('vehicle-requests.store'), [
            'purpose'            => 'Errand',
            'destination'        => 'City Hall',
            'date_needed'        => ['2027-05-01'],
            'time_of_departure'  => '08:00',
            'eta'                => '17:00',
            'vehicle_type'       => 'Van',
            'passengers'         => 1,
            'division_chief_id'  => $other->id,
        ]);

        $response->assertSessionDoesntHaveErrors('vehicle');
        $this->assertDatabaseHas('vehicle_requests', [
            'requestor_id' => $other->id,
            'vehicle_type' => 'Van',
            'status'       => 'Pending',
        ]);
    }
}
