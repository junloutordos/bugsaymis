<?php

namespace Tests\Feature\ServiceRequests;

use App\Models\DigitalSignature;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceRequestSignatureTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function grantPermissions(User $user, array $permissionNames): void
    {
        $role = Role::create(['name' => 'SR Test '.uniqid()]);
        foreach ($permissionNames as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'GSU', 'description' => $name]);
            $role->permissions()->attach($permission);
        }
        $user->roles()->attach($role);
    }

    /** @return array{0: User, 1: User, 2: ServiceRequest} [chief, employee, serviceRequest] */
    private function pendingRequestWithChief(): array
    {
        $chief = User::factory()->create();
        $this->grantPermissions($chief, ['facilities.dc-approve']);

        $division = Division::create([
            'division_name'     => 'Test Division '.uniqid(),
            'acronym'           => 'TD',
            'division_chief_id' => $chief->id,
            'status'            => 'active',
        ]);

        $employee = User::factory()->create(['division_id' => $division->id]);

        $serviceRequest = ServiceRequest::create([
            'service_type' => 'Photocopying',
            'date_needed'  => now()->addDay()->toDateString(),
            'purposes'     => 'Test',
            'status'       => 'Pending',
            'requestor_id' => $employee->id,
        ]);

        return [$chief, $employee, $serviceRequest];
    }

    public function test_dc_approval_succeeds_and_signs_when_chief_has_no_pin(): void
    {
        [$chief, , $serviceRequest] = $this->pendingRequestWithChief();

        $response = $this->actingAs($chief)->post(route('service-requests.approve.inapp', $serviceRequest->id));

        $response->assertSessionHas('success');
        $this->assertEquals('Approved', $serviceRequest->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', [
            'signable_type' => ServiceRequest::class,
            'signable_id'   => $serviceRequest->id,
            'signer_id'     => $chief->id,
        ]);
    }

    public function test_dc_approval_is_rejected_and_not_signed_when_pin_is_wrong(): void
    {
        [$chief, , $serviceRequest] = $this->pendingRequestWithChief();
        app(DigitalSignatureService::class)->setPin($chief, '1234');

        $response = $this->actingAs($chief)->post(route('service-requests.approve.inapp', $serviceRequest->id), [
            'pin' => '9999',
        ]);

        $response->assertSessionHasErrors('pin');
        $this->assertEquals('Pending', $serviceRequest->fresh()->status);
        $this->assertDatabaseMissing('digital_signatures', [
            'signable_type' => ServiceRequest::class,
            'signable_id'   => $serviceRequest->id,
        ]);
    }

    public function test_dc_approval_succeeds_and_signs_when_pin_is_correct(): void
    {
        [$chief, , $serviceRequest] = $this->pendingRequestWithChief();
        app(DigitalSignatureService::class)->setPin($chief, '1234');

        $response = $this->actingAs($chief)->post(route('service-requests.approve.inapp', $serviceRequest->id), [
            'pin' => '1234',
        ]);

        $response->assertSessionHas('success');
        $this->assertEquals('Approved', $serviceRequest->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', [
            'signable_type' => ServiceRequest::class,
            'signable_id'   => $serviceRequest->id,
            'signer_id'     => $chief->id,
        ]);
    }

    public function test_fad_approval_succeeds_and_signs_when_fad_chief_has_no_pin(): void
    {
        [, , $serviceRequest] = $this->pendingRequestWithChief();
        $serviceRequest->update(['status' => 'Approved']);

        $fadChief = User::factory()->create(['position' => 'FAD Chief']);
        $this->grantPermissions($fadChief, ['facilities.fad-approve']);

        $response = $this->actingAs($fadChief)->post(route('service-requests.fad-action', $serviceRequest->id), [
            'action' => 'approve',
        ]);

        $response->assertSessionHas('success');
        $this->assertEquals('FAD Approved', $serviceRequest->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', [
            'signable_type' => ServiceRequest::class,
            'signable_id'   => $serviceRequest->id,
            'signer_id'     => $fadChief->id,
        ]);
    }

    public function test_fad_approval_is_rejected_and_not_signed_when_pin_is_wrong(): void
    {
        [, , $serviceRequest] = $this->pendingRequestWithChief();
        $serviceRequest->update(['status' => 'Approved']);

        $fadChief = User::factory()->create(['position' => 'FAD Chief']);
        $this->grantPermissions($fadChief, ['facilities.fad-approve']);
        app(DigitalSignatureService::class)->setPin($fadChief, '1234');

        $response = $this->actingAs($fadChief)->post(route('service-requests.fad-action', $serviceRequest->id), [
            'action' => 'approve',
            'pin'    => '9999',
        ]);

        $response->assertSessionHasErrors('pin');
        $this->assertEquals('Approved', $serviceRequest->fresh()->status);
        $this->assertDatabaseMissing('digital_signatures', [
            'signable_type' => ServiceRequest::class,
            'signable_id'   => $serviceRequest->id,
        ]);
    }
}
