<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\ITJobRequest;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

class ItJobRequestDelegationTest extends TestCase
{
    use AssumesSignerPin, DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        $this->chief = $this->approver();
        $this->delegate = $this->emp();
        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    private function job(User $requester): ITJobRequest
    {
        return ITJobRequest::create([
            'itjr_no' => 'ITJR-T-'.random_int(1000, 9999), 'user_id' => $requester->id, 'category' => 'Hardware', 'title' => 'Printer',
            'description' => 'Jam', 'status' => 'Pending Division Chief Approval', 'divisionchief' => 'x', 'divisionchief_id' => $this->chief->id, 'assignedto' => $this->admin()->id,
        ]);
    }

    public function test_delegate_approves_the_chiefs_request_as_themselves(): void
    {
        $job = $this->job($this->emp());

        $this->actingAs($this->delegate)->postJson("/inbox/it_job_requests/{$job->id}/approve", ['pin' => '123456']);

        $this->assertSame('Pending OCD Approval', $job->fresh()->status);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
        $this->assertDatabaseMissing('digital_signatures', ['signer_id' => $this->chief->id]);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->where('action', 'approved')->count());
    }

    public function test_delegate_declines_it(): void
    {
        $job = $this->job($this->emp());

        $this->actingAs($this->delegate)->postJson("/inbox/it_job_requests/{$job->id}/decline", ['reason' => 'Not needed']);

        $this->assertSame(1, DelegationAction::where('action', 'declined')->count());
        $this->assertNotSame('Pending Division Chief Approval', $job->fresh()->status);
    }

    public function test_the_delegate_cannot_approve_their_own_request_or_someone_elses_chief(): void
    {
        $own = $this->job($this->delegate);
        $this->actingAs($this->delegate)->postJson("/inbox/it_job_requests/{$own->id}/approve")->assertForbidden();

        $other = $this->job($this->emp());
        $other->update(['divisionchief_id' => $this->approver()->id]);
        $this->actingAs($this->delegate)->postJson("/inbox/it_job_requests/{$other->id}/approve")->assertForbidden();
    }
}
