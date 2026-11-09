<?php

namespace Tests\Feature;

use App\Models\MessengerialRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerialOcdApprovalTest extends TestCase
{
    use RefreshDatabase;

    /** An OCD holding only the seeded messengerial.ocd-approve permission (no DivisionChief role). */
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
            'user_id'           => $requester->id,
            'requestor'         => $requester->name,
            'purpose'           => 'Deliver documents',
            'destination'       => 'Butuan City',
            'reference_no'      => $ref,
            'status'            => 'Pending Division Chief Approval',
            'division_chief_id' => $assignedTo->id,
        ]);
    }

    public function test_ocd_sees_assigned_messengerial_request_in_inbox_but_not_others(): void
    {
        $ocd = $this->makeOcd();
        $mine = $this->pending($ocd, 'MSG-OCD-1');
        $this->pending(User::factory()->create(), 'MSG-OTHER-1');

        $tabs = (new ApprovalInboxService($ocd))->getPendingItems();
        $tab = collect($tabs)->firstWhere('type', 'messengerial_requests');

        $this->assertNotNull($tab, 'Messengerial tab missing from OCD inbox');
        $this->assertSame(1, $tab['count']);
        $this->assertSame($mine->id, $tab['items'][0]['id']);
    }

    public function test_ocd_can_open_for_approval_page(): void
    {
        $ocd = $this->makeOcd();
        $this->pending($ocd, 'MSG-OCD-2');

        $this->actingAs($ocd)->get(route('messengerial.for-approval'))->assertOk();
    }

    public function test_ocd_cannot_act_on_request_assigned_to_someone_else(): void
    {
        $ocd = $this->makeOcd();
        $other = $this->pending(User::factory()->create(), 'MSG-OTHER-2');

        $this->actingAs($ocd)
            ->post(route('messengerial.division-chief-action', $other), ['action' => 'reject'])
            ->assertForbidden();
    }
}
