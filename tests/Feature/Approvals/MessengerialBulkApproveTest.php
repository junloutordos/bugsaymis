<?php

namespace Tests\Feature\Approvals;

use App\Models\MessengerialRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerialBulkApproveTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private function makeOcd(): User
    {
        $ocd = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'OCD']);
        $role->permissions()->syncWithoutDetaching(
            Permission::firstOrCreate(['name' => 'messengerial.ocd-approve'], ['module' => 'Messengerial', 'description' => 'OCD approval'])
        );
        $ocd->roles()->attach($role->id);

        return $ocd;
    }

    private function pending(User $assignedTo, string $ref): MessengerialRequest
    {
        $requester = User::factory()->create();

        return MessengerialRequest::create([
            'user_id' => $requester->id, 'requestor' => $requester->name, 'email' => $requester->email,
            'purpose' => 'Deliver documents', 'destination' => 'Butuan City', 'reference_no' => $ref,
            'status' => 'Pending Division Chief Approval', 'division_chief_id' => $assignedTo->id,
        ]);
    }

    public function test_ocd_bulk_approves_all_selected_messengerial_requests(): void
    {
        $ocd = $this->makeOcd();
        $ocd->forceFill(['signature_pin' => '123456'])->save();
        $a = $this->pending($ocd, 'MSG-B-1');
        $b = $this->pending($ocd, 'MSG-B-2');
        $extra = collect(range(3, 8))->map(fn ($i) => $this->pending($ocd, "MSG-B-$i"));

        $res = $this->actingAs($ocd)->postJson('/inbox/bulk-approve', ['type' => 'messengerial_requests', 'ids' => [$a->id, $b->id, ...$extra->pluck('id')->all()], 'pin' => '123456']);
        fwrite(STDERR, "\nBULK: ".$res->getStatusCode().' '.$res->getContent()."\n");

        $res->assertOk();
        $this->assertCount(8, $res->json('approved'));
        $this->assertSame('Approved', $a->fresh()->status);
        $this->assertSame('Approved', $b->fresh()->status);
    }
}
