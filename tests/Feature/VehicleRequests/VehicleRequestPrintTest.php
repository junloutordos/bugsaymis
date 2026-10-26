<?php

namespace Tests\Feature\VehicleRequests;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleRequestPrintTest extends TestCase
{
    use RefreshDatabase;

    private function gsu(): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'VR Print '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'vehicles.manage'], ['module' => 'Vehicles', 'description' => 'vehicles.manage']));
        $user->roles()->attach($role);

        return $user;
    }

    private function pages(string $pdf): int
    {
        preg_match('#/Type\s*/Pages\b.*?/Count\s+(\d+)#s', $pdf, $m);

        return (int) ($m[1] ?? 0);
    }

    public function test_the_permit_pdf_has_the_trip_ticket_as_its_second_page(): void
    {
        $vr = VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'OCD Approved', 'driver_id' => User::factory()->create()->id]);

        $response = $this->actingAs($this->gsu())->get(route('vehicle-requests.print', $vr->id));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame(2, $this->pages($response->streamedContent()));
    }

    public function test_it_prints_without_a_driver_as_two_pages(): void
    {
        $vr = VehicleRequest::factory()->create([
            'requestor_id' => User::factory()->create()->id, 'status' => 'Completed', 'driver_id' => null,
            'date_needed_multiple' => null,
        ]);

        $response = $this->actingAs($this->gsu())->get(route('vehicle-requests.print', $vr->id));

        $response->assertOk();
        $this->assertSame(2, $this->pages($response->streamedContent()));
    }

    public function test_it_still_prints_with_many_travel_dates_and_a_long_destination(): void
    {
        $dates = collect(range(1, 12))->map(fn ($d) => now()->addDays($d)->toDateString())->all();
        $vr = VehicleRequest::factory()->create([
            'requestor_id' => User::factory()->create()->id, 'status' => 'OCD Approved',
            'date_needed_multiple' => $dates, 'destination' => str_repeat('Butuan City Provincial Capitol, ', 4),
        ]);

        $response = $this->actingAs($this->gsu())->get(route('vehicle-requests.print', $vr->id));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_printing_still_needs_permission_and_an_approved_request(): void
    {
        $approved = VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'OCD Approved']);
        $pending = VehicleRequest::factory()->create(['requestor_id' => User::factory()->create()->id, 'status' => 'Pending']);

        $this->actingAs(User::factory()->create())->get(route('vehicle-requests.print', $approved->id))->assertForbidden();
        $this->actingAs($this->gsu())->get(route('vehicle-requests.print', $pending->id))->assertForbidden();
    }
}
