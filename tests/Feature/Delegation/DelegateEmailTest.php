<?php

namespace Tests\Feature\Delegation;

use App\Mail\ApprovalActionNeededMail;
use App\Models\Permission;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Services\Approvals\ApproverEmailService;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegateEmailTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private User $chief;
    private User $delegate;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['vehicle_requests'], 'approvals.emails_enabled' => true]);

        $this->chief = $this->approver();
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'vehicles.dc-approve'], ['module' => 'vehicles'])->id]);
        $this->chief = $this->chief->fresh();
        $this->delegate = $this->emp();
        $r = $this->acceptedRequest($this->chief, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegate_is_emailed_about_a_new_delegated_item_with_who_they_act_for(): void
    {
        app(ApproverEmailService::class)->run();   // baseline for everyone
        VehicleRequest::factory()->create(['requestor_id' => $this->emp()->id, 'division_chief_id' => $this->chief->id, 'status' => 'Pending']);

        app(ApproverEmailService::class)->run();
        app(ApproverEmailService::class)->run();   // never twice

        Mail::assertQueued(ApprovalActionNeededMail::class, 1);
        Mail::assertQueued(ApprovalActionNeededMail::class, fn ($m) => $m->hasTo($this->delegate->email) && ($m->item['delegated_for']['name'] ?? null) === $this->chief->name);
    }
}
