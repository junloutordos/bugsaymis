<?php

namespace Tests\Feature\Delegation;

use App\Models\DelegationAction;
use App\Models\HR\HrDocumentRequest;
use App\Models\HR\HrDocumentRequestType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use App\Services\HR\HrDocumentRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class HrDocumentDelegationTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private User $ocd;
    private User $delegate;
    private HrDocumentRequest $doc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['hr_document_requests']]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('s3')->put('signatures/ocd.png', $png);
        Storage::disk('s3')->put('signatures/delegate.png', $png);

        $perm = Permission::firstOrCreate(['name' => 'hr.document-requests.ocd-approve'], ['module' => 'HR Document Requests', 'description' => 'x']);
        $role = Role::firstOrCreate(['name' => 'OCD']);
        $role->permissions()->syncWithoutDetaching([$perm->id]);
        $this->ocd = $this->emp(['electronic_signature' => 'signatures/ocd.png', 'signature_pin' => bcrypt('111111')]);
        $this->ocd->roles()->attach($role);
        $this->ocd = $this->ocd->fresh();
        $this->delegate = $this->emp(['electronic_signature' => 'signatures/delegate.png', 'signature_pin' => bcrypt('222222')]);

        $processor = $this->emp();
        $type = HrDocumentRequestType::create(['code' => 'TEST-OCD', 'name' => 'OCD Certification', 'description' => 't', 'template_key' => 'employment',
            'requires_ocd_approval' => true, 'signatory' => 'ocd', 'sla_business_days' => 3, 'supports_digital' => true, 'supports_pickup' => true, 'is_active' => true]);
        $svc = app(HrDocumentRequestService::class);
        $employee = $this->emp(['position' => 'Specialist']);
        $this->doc = $svc->submit($employee, $type, ['purpose' => 'Loan', 'copies' => 1, 'delivery_method' => 'digital']);
        $svc->start($this->doc->load(['type', 'requester']), $processor);
        $svc->saveDraft($this->doc, $processor, ['employee_name' => 'X', 'position' => 'Specialist', 'body' => 'Body', 'service_rows' => [], 'certification_clause' => 'Issued.'], 'Ready');
        $svc->routeToOcd($this->doc->load('type'), $processor);

        $r = $this->acceptedRequest($this->ocd, $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegate_approves_with_their_own_pin_and_signature(): void
    {
        $this->actingAs($this->delegate)->post(route('approvals.approve', ['type' => 'hr_document_requests', 'id' => $this->doc->id]), ['pin' => '222222']);

        $doc = $this->doc->fresh();
        $this->assertSame('ready_for_release', $doc->status);
        $this->assertSame($this->delegate->id, (int) $doc->ocd_approver_id);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->count());
    }

    public function test_the_delegators_pin_does_not_work_for_the_delegate(): void
    {
        $this->actingAs($this->delegate)->post(route('approvals.approve', ['type' => 'hr_document_requests', 'id' => $this->doc->id]), ['pin' => '111111'])
            ->assertSessionHasErrors('pin');

        $this->assertSame('pending_ocd_approval', $this->doc->fresh()->status);
        $this->assertSame(0, DelegationAction::count());
    }

    public function test_an_uncovered_person_is_refused(): void
    {
        $this->actingAs($this->emp())->post(route('approvals.approve', ['type' => 'hr_document_requests', 'id' => $this->doc->id]), ['pin' => '1'])->assertForbidden();
    }
}
