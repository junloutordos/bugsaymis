<?php

namespace Tests\Feature\ServiceRequests;

use App\Enums\ApprovalStep;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ServiceRequestChiefSkipTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function giveRole(User $user, string $name, array $perms = []): void
    {
        $role = Role::firstOrCreate(['name' => $name]);
        foreach ($perms as $p) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'GSU', 'description' => $p])->id]);
        }
        $user->roles()->syncWithoutDetaching([$role->id]);
    }

    private function chiefAndDivision(): array
    {
        $chief = User::factory()->create();
        $this->giveRole($chief, 'DivisionChief', ['facilities.create', 'facilities.dc-approve']);
        $division = Division::create(['division_name' => 'Div '.uniqid(), 'acronym' => 'DV', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $chief->update(['division_id' => $division->id]);

        return [$chief, $division];
    }

    private function payload(): array
    {
        return ['service_type' => 'Photocopying', 'date_needed' => now()->addDay()->toDateString(), 'purposes' => 'Test'];
    }

    public function test_chief_request_skips_dc_and_goes_to_fad(): void
    {
        Mail::fake();
        [$chief] = $this->chiefAndDivision();
        $fad = User::factory()->create(['position' => 'FAD Chief']);

        $this->actingAs($chief)->post(route('service-requests.store'), $this->payload())->assertSessionHas('success');

        $sr = ServiceRequest::firstOrFail();
        $this->assertSame('Approved', $sr->status);
        $this->assertDatabaseHas('approval_snapshots', [
            'approvable_type' => ServiceRequest::class, 'approvable_id' => $sr->id,
            'step' => ApprovalStep::REQ_DIVISION_CHIEF, 'action' => 'skipped', 'status' => 'skipped',
        ]);
        Mail::assertQueued(\App\Mail\ServiceRequestFADMail::class, fn ($m) => $m->hasTo($fad->email));
        Mail::assertNotQueued(\App\Mail\ServiceRequestCreatedMail::class);
    }

    public function test_employee_request_still_goes_to_their_chief(): void
    {
        Mail::fake();
        [$chief, $division] = $this->chiefAndDivision();
        $employee = User::factory()->create(['division_id' => $division->id]);
        $this->giveRole($employee, 'Employee', ['facilities.create']);

        $this->actingAs($employee)->post(route('service-requests.store'), $this->payload());

        $this->assertSame('Pending', ServiceRequest::firstOrFail()->status);
        Mail::assertQueued(\App\Mail\ServiceRequestCreatedMail::class, fn ($m) => $m->hasTo($chief->email));
        Mail::assertNotQueued(\App\Mail\ServiceRequestFADMail::class);
    }

    public function test_ocd_does_not_see_chief_request_and_fad_does(): void
    {
        Mail::fake();
        [$chief] = $this->chiefAndDivision();
        $this->actingAs($chief)->post(route('service-requests.store'), $this->payload());

        $ocd = User::factory()->create();
        $this->giveRole($ocd, 'OCD');
        $fad = User::factory()->create(['position' => 'FAD Chief']);
        $this->giveRole($fad, 'FAD Chief', ['facilities.fad-approve']);

        $items = fn (User $u) => collect((new ApprovalInboxService($u))->getPendingItems())->firstWhere('type', 'service_requests')['items'] ?? [];

        $this->assertCount(0, $items($ocd));
        $this->assertCount(1, $items($fad));
    }

    public function test_fad_can_approve_chief_request(): void
    {
        Mail::fake();
        [$chief] = $this->chiefAndDivision();
        $this->actingAs($chief)->post(route('service-requests.store'), $this->payload());
        $sr = ServiceRequest::firstOrFail();

        $fad = User::factory()->create(['position' => 'FAD Chief']);
        $this->giveRole($fad, 'FAD Chief', ['facilities.fad-approve']);

        $this->actingAs($fad)->post(route('service-requests.fad-action', $sr->id), ['action' => 'approve'])->assertSessionHas('success');
        $this->assertSame('FAD Approved', $sr->fresh()->status);
    }
}
