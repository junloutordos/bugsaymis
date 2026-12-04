<?php

namespace Tests\Feature\FacilityRequests;

use App\Models\Facility;
use App\Models\FacilityRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FacilityRequestCancellationTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function grantFacilitiesManage(User $user): void
    {
        $role = Role::create(['name' => 'FR Test '.uniqid()]);
        $permission = Permission::firstOrCreate(['name' => 'facilities.manage'], ['module' => 'Facilities', 'description' => 'facilities.manage']);
        $role->permissions()->attach($permission);
        $user->roles()->attach($role);
    }

    private function makeRequest(User $requester, array $overrides = []): FacilityRequest
    {
        return FacilityRequest::create(array_merge([
            'requestor_id' => $requester->id,
            'activity'     => 'Test Activity',
            'status'       => 'Pending',
            'date_filed'   => now(),
        ], $overrides));
    }

    public function test_requester_can_cancel_own_pending_request_without_reason(): void
    {
        $requester = User::factory()->create();
        $fr = $this->makeRequest($requester);

        $response = $this->actingAs($requester)->post(route('facility-requests.cancel', $fr->id));

        $response->assertSessionHas('success');
        $fr->refresh();
        $this->assertSame('Cancelled', $fr->status);
        $this->assertSame($requester->id, $fr->cancelled_by);
        $this->assertNotNull($fr->cancelled_at);
        $this->assertNull($fr->cancel_reason);
    }

    public function test_gsu_head_can_cancel_someone_elses_request_with_reason_and_notifies_requester(): void
    {
        Mail::fake();

        $requester = User::factory()->create(['email' => 'requester@example.com']);
        $gsu = User::factory()->create();
        $this->grantFacilitiesManage($gsu);

        $fr = $this->makeRequest($requester, ['status' => 'Approved']);

        $response = $this->actingAs($gsu)->post(route('facility-requests.cancel', $fr->id), [
            'cancel_reason' => 'Event postponed indefinitely.',
        ]);

        $response->assertSessionHas('success');
        $fr->refresh();
        $this->assertSame('Cancelled', $fr->status);
        $this->assertSame($gsu->id, $fr->cancelled_by);
        $this->assertSame('Event postponed indefinitely.', $fr->cancel_reason);

        Mail::assertQueued(\App\Mail\FacilityRequestStatusMail::class);
    }

    public function test_gsu_head_cancelling_someone_elses_request_requires_a_reason(): void
    {
        $requester = User::factory()->create();
        $gsu = User::factory()->create();
        $this->grantFacilitiesManage($gsu);

        $fr = $this->makeRequest($requester);

        $response = $this->actingAs($gsu)->post(route('facility-requests.cancel', $fr->id));

        $response->assertSessionHasErrors('cancel_reason');
        $this->assertSame('Pending', $fr->fresh()->status);
    }

    public function test_unrelated_user_cannot_cancel_someone_elses_request(): void
    {
        $requester = User::factory()->create();
        $stranger = User::factory()->create();

        $fr = $this->makeRequest($requester);

        $response = $this->actingAs($stranger)->post(route('facility-requests.cancel', $fr->id), [
            'cancel_reason' => 'Not my request.',
        ]);

        $response->assertForbidden();
        $this->assertSame('Pending', $fr->fresh()->status);
    }

    public function test_cannot_cancel_an_already_cancelled_or_declined_request(): void
    {
        $requester = User::factory()->create();
        $fr = $this->makeRequest($requester, ['status' => 'Declined']);

        $response = $this->actingAs($requester)->post(route('facility-requests.cancel', $fr->id));

        $response->assertSessionHas('error');
        $this->assertSame('Declined', $fr->fresh()->status);
    }

    public function test_cancelling_a_request_frees_the_venue_for_the_same_date(): void
    {
        $facility = Facility::create(['name' => 'Test Hall '.uniqid()]);
        $requester = User::factory()->create();
        $other = User::factory()->create();

        $fr = $this->makeRequest($requester, [
            'status'     => 'Pending',
            'venue'      => [$facility->id],
            'date_start' => '2027-06-01',
            'date_end'   => '2027-06-01',
            'time_start' => '08:00',
            'time_end'   => '17:00',
        ]);

        $this->actingAs($requester)->post(route('facility-requests.cancel', $fr->id))->assertSessionHas('success');

        $response = $this->actingAs($other)->post(route('facility-requests.store'), [
            'venue'      => [$facility->id],
            'date_start' => '2027-06-01',
            'date_end'   => '2027-06-01',
            'time_start' => '08:00',
            'time_end'   => '17:00',
            'activity'   => 'Another Event',
        ]);

        $response->assertSessionDoesntHaveErrors('venue');
        $this->assertDatabaseHas('facility_requests', [
            'requestor_id' => $other->id,
            'status'       => 'Pending',
        ]);
    }
}
