<?php

namespace Tests\Feature\Security;

use App\Models\MessengerialRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Security audit 2026-11-15: any employee could edit/delete anyone's Pending messengerial request and set status/user_id via mass assignment. */
class MessengerialOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function request(User $owner, string $status = 'Pending'): MessengerialRequest
    {
        return MessengerialRequest::forceCreate([
            'user_id' => $owner->id, 'requestor' => $owner->name, 'unit' => 'OCD', 'purpose' => 'Original purpose',
            'destination' => 'Butuan', 'status' => $status,
        ]);
    }

    public function test_another_employee_cannot_update_or_delete_someone_elses_request(): void
    {
        $owner = User::factory()->create();
        $req = $this->request($owner);
        $other = User::factory()->create();

        $this->actingAs($other)->putJson("/messengerial/{$req->id}", ['purpose' => 'hijacked', 'status' => 'Approved'])->assertForbidden();
        $this->actingAs($other)->deleteJson("/messengerial/{$req->id}")->assertForbidden();

        $fresh = $req->fresh();
        $this->assertSame('Original purpose', $fresh->purpose);
        $this->assertSame('Pending', $fresh->status);
    }

    public function test_owner_can_edit_descriptive_fields_but_cannot_change_status_or_owner(): void
    {
        $owner = User::factory()->create();
        $req = $this->request($owner);
        $other = User::factory()->create();

        $this->actingAs($owner)->putJson("/messengerial/{$req->id}", [
            'purpose' => 'Updated purpose', 'status' => 'Approved', 'user_id' => $other->id, 'courier_cost' => 9999,
        ])->assertRedirect();

        $fresh = $req->fresh();
        $this->assertSame('Updated purpose', $fresh->purpose);
        $this->assertSame('Pending', $fresh->status);
        $this->assertSame($owner->id, (int) $fresh->user_id);
        $this->assertNull($fresh->courier_cost);
    }

    public function test_owner_can_delete_own_pending_request_but_not_after_it_moves_on(): void
    {
        $owner = User::factory()->create();
        $pending = $this->request($owner);
        $approved = $this->request($owner, 'Approved');

        $this->actingAs($owner)->deleteJson("/messengerial/{$pending->id}")->assertRedirect();
        $this->actingAs($owner)->deleteJson("/messengerial/{$approved->id}")->assertForbidden();
        $this->assertNull(MessengerialRequest::find($pending->id));
    }

    public function test_administrator_can_still_update_and_delete(): void
    {
        $owner = User::factory()->create();
        $req = $this->request($owner, 'Approved');
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->actingAs($admin->fresh())->putJson("/messengerial/{$req->id}", ['purpose' => 'Admin edit'])->assertRedirect();
        $this->actingAs($admin->fresh())->deleteJson("/messengerial/{$req->id}")->assertRedirect();
    }
}
