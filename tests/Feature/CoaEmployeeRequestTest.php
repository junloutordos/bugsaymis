<?php

namespace Tests\Feature;

use App\Jobs\ProcessCoaIssue;
use App\Mail\CoaIssuedMail;
use App\Mail\CoaRequesterIssuedMail;
use App\Mail\CoaRequestDeclinedMail;
use App\Models\Administration\CoaVisit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CoaEmployeeRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    public function test_seeder_grants_request_to_every_employee_role_but_not_mobile_accounts(): void
    {
        foreach (['Staff', 'GSU Head', 'Registrar', 'Parent', 'Student'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }

        $this->seed(\Database\Seeders\AdministrationModulesPermissionSeeder::class);

        $has = fn (string $r) => Role::where('name', $r)->first()->permissions()->where('name', 'coa.request')->exists();
        $this->assertTrue($has('Staff'));
        $this->assertTrue($has('GSU Head'));
        $this->assertTrue($has('Registrar'));
        $this->assertFalse($has('Parent'));
        $this->assertFalse($has('Student'));
    }

    public function test_employee_files_a_request_and_ocd_is_notified(): void
    {
        $ocd = $this->ocd();
        $employee = $this->employee();

        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect();

        $visit = CoaVisit::with('certificates')->firstOrFail();
        $this->assertSame('requested', $visit->status);
        $this->assertSame('employee', $visit->origin);
        $this->assertSame($employee->id, (int) $visit->created_by);
        $this->assertCount(2, $visit->certificates);
        $this->assertNull($visit->certificates->first()->control_number);
        $this->assertSame(1, $ocd->notifications()->count());
    }

    public function test_submission_requires_a_visitor_with_a_valid_email(): void
    {
        $employee = $this->employee();
        $bad = $this->payload();
        $bad['visitors'][0]['email'] = 'not-an-email';

        $this->actingAs($employee)->post(route('coa.requests.store'), $bad)
            ->assertSessionHasErrors('visitors.0.email');
        $this->actingAs($employee)->post(route('coa.requests.store'), [...$this->payload(), 'visitors' => []])
            ->assertSessionHasErrors('visitors');
        $this->assertSame(0, CoaVisit::count());
    }

    public function test_user_without_the_request_permission_is_blocked(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('coa.requests.store'), $this->payload())
            ->assertForbidden();
    }

    public function test_requests_list_only_shows_own_requests(): void
    {
        $mine = $this->employee();
        $other = $this->employee('Other');
        $this->actingAs($mine)->post(route('coa.requests.store'), $this->payload());
        $this->actingAs($other)->post(route('coa.requests.store'), $this->payload());

        $this->actingAs($mine)->get(route('coa.requests.index'))
            ->assertInertia(fn ($p) => $p->component('Administration/COA/MyRequests')->has('requests', 1));
    }

    public function test_only_owner_can_cancel_and_only_while_requested(): void
    {
        $this->ocd();
        $owner = $this->employee();
        $other = $this->employee('Other');
        $this->actingAs($owner)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $this->actingAs($other)->post(route('coa.requests.cancel', $visit))->assertForbidden();
        $this->actingAs($owner)->post(route('coa.requests.cancel', $visit))->assertRedirect();
        $this->assertSame('cancelled', $visit->fresh()->status);
        $this->actingAs($owner)->post(route('coa.requests.cancel', $visit))->assertStatus(409);
    }

    public function test_pending_request_shows_in_ocd_inbox_and_pin_approval_issues_all_certificates(): void
    {
        Queue::fake();
        $ocd = $this->ocd();
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $tab = collect((new ApprovalInboxService($ocd))->getPendingItems())->firstWhere('type', 'coa_requests');
        $this->assertSame(1, $tab['count']);

        $url = route('approvals.approve', ['type' => 'coa_requests', 'id' => $visit->id]);
        $this->actingAs($ocd)->post($url, ['pin' => 'wrong'])->assertSessionHasErrors('pin');
        $this->assertSame('requested', $visit->fresh()->status);
        $this->assertNull($visit->certificates()->first()->control_number);

        $this->actingAs($ocd)->post($url, ['pin' => '654321'])->assertRedirect();

        $visit->refresh()->load('certificates');
        $this->assertSame('issued', $visit->status);
        $this->assertSame($ocd->id, (int) $visit->decided_by);
        $numbers = $visit->certificates->pluck('control_number')->all();
        $this->assertCount(2, array_unique($numbers));
        $this->assertMatchesRegularExpression('/^COA-\d{4}-\d{4}$/', $numbers[0]);
        foreach ($visit->certificates as $cert) {
            $this->assertNotNull($cert->content_hash);
            $this->assertDatabaseHas('digital_signatures', [
                'signable_type' => get_class($cert),
                'signable_id' => $cert->id,
                'signer_id' => $ocd->id,
            ]);
        }
        Queue::assertPushed(ProcessCoaIssue::class, fn ($j) => $j->visitId === $visit->id);

        // second approval attempt is refused
        $this->actingAs($ocd)->post($url, ['pin' => '654321'])->assertStatus(409);
    }

    public function test_issue_job_emails_each_visitor_and_the_requester(): void
    {
        Queue::fake();
        Mail::fake();
        $ocd = $this->ocd();
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();
        $this->actingAs($ocd)->post(route('approvals.approve', ['type' => 'coa_requests', 'id' => $visit->id]), ['pin' => '654321']);

        (new ProcessCoaIssue($visit->id))->handle(app(\App\Services\CertificateOfAppearanceService::class));

        Mail::assertSent(CoaIssuedMail::class, 2);
        Mail::assertSent(CoaRequesterIssuedMail::class, fn ($m) => $m->hasTo($employee->email));
        $this->assertSame(['sent', 'sent'], $visit->certificates()->pluck('email_status')->all());
    }

    public function test_decline_records_reason_notifies_and_emails_requester(): void
    {
        Mail::fake();
        $ocd = $this->ocd();
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $this->actingAs($ocd)->post(route('approvals.decline', ['type' => 'coa_requests', 'id' => $visit->id]), [
            'reason' => 'Visit was not logged at the gate.',
        ])->assertRedirect();

        $visit->refresh();
        $this->assertSame('declined', $visit->status);
        $this->assertSame('Visit was not logged at the gate.', $visit->decision_remarks);
        $this->assertNull($visit->certificates()->first()->control_number);
        Mail::assertSent(CoaRequestDeclinedMail::class, fn ($m) => $m->hasTo($employee->email));
        $this->assertSame(1, $employee->notifications()->count());
    }

    public function test_non_ocd_cannot_approve(): void
    {
        $this->ocd();
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $this->actingAs($employee)
            ->post(route('approvals.approve', ['type' => 'coa_requests', 'id' => $visit->id]), ['pin' => '1'])
            ->assertForbidden();
        $this->assertSame('requested', $visit->fresh()->status);
    }

    public function test_owner_can_download_issued_pdf_but_others_cannot(): void
    {
        Queue::fake();
        $ocd = $this->ocd();
        $owner = $this->employee();
        $other = $this->employee('Other');
        $this->actingAs($owner)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $cert = $visit->certificates()->first();
        $this->actingAs($owner)->get(route('coa.requests.pdf', $cert))->assertNotFound(); // not issued yet

        $this->actingAs($ocd)->post(route('approvals.approve', ['type' => 'coa_requests', 'id' => $visit->id]), ['pin' => '654321']);
        $this->actingAs($other)->get(route('coa.requests.pdf', $cert))->assertForbidden();
        $this->actingAs($owner)->get(route('coa.requests.pdf', $cert))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_admin_index_excludes_employee_requests_and_cannot_issue_them(): void
    {
        $this->ocd();
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('coa.requests.store'), $this->payload());
        $visit = CoaVisit::firstOrFail();

        $admin = $this->userWithPermissions('Records Clerk', ['coa.manage'], 'RecordsTest');
        $this->actingAs($admin)->get(route('coa.index'))
            ->assertInertia(fn ($p) => $p->has('visits', 0));
        $this->actingAs($admin)->post(route('coa.issue', $visit))->assertStatus(422);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function payload(): array
    {
        return [
            'purpose' => 'Benchmarking on laboratory facilities',
            'office_visited' => 'Science Laboratory',
            'date_from' => '2026-10-01',
            'date_to' => null,
            'visitors' => [
                ['visitor_name' => 'Ana Reyes', 'organization' => 'DepEd Caraga', 'position' => 'Supervisor', 'email' => 'ana@example.com'],
                ['visitor_name' => 'Ben Cruz', 'organization' => 'DepEd Caraga', 'position' => null, 'email' => 'ben@example.com'],
            ],
        ];
    }

    private function employee(string $name = 'Requester'): User
    {
        return $this->userWithPermissions($name, ['coa.request'], 'CoaEmployeeTest');
    }

    private function ocd(): User
    {
        Storage::disk('s3')->put('signatures/ocd.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        return $this->userWithPermissions('OCD Approver', ['coa.approve'], 'OCD', [
            'electronic_signature' => 'signatures/ocd.png',
            'signature_pin' => bcrypt('654321'),
        ]);
    }

    private function userWithPermissions(string $name, array $permissions, string $roleName, array $attributes = []): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        foreach ($permissions as $perm) {
            $p = Permission::firstOrCreate(['name' => $perm], ['module' => 'Administration', 'description' => $perm]);
            $role->permissions()->syncWithoutDetaching([$p->id]);
        }
        $user = User::factory()->create(['name' => $name, ...$attributes]);
        $user->roles()->attach($role);

        return $user->fresh();
    }
}
