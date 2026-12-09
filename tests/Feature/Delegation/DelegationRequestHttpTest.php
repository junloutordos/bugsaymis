<?php

namespace Tests\Feature\Delegation;

use App\Models\AccessDelegation;
use App\Models\DelegationRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegationRequestHttpTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
    }

    private function props(User $as, string $url): array
    {
        return $this->actingAs($as)->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())])
            ->assertOk()->json();
    }

    private function body(User $delegator, User $delegate, array $over = []): array
    {
        return $over + [
            'delegator_id' => $delegator->id, 'delegate_id' => $delegate->id,
            'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(8)->toDateString(),
            'reason' => 'Annual leave', 'pause_delegator' => false,
            'so' => ['source' => 'upload', 'number' => 'SO-2026-014', 'date' => '2026-12-01', 'file' => 'x', 'filename' => 'so.pdf'],
        ];
    }

    public function test_index_lists_outgoing_and_incoming_for_the_viewer(): void
    {
        [$boss, $dep, $other] = [$this->approver(), $this->emp(), $this->emp()];
        $out = $this->filedRequest($boss, $dep);
        $in = $this->filedRequest($this->approver(), $boss->fresh());

        $page = $this->props($boss, route('delegation.index'));

        $this->assertSame('Delegation/Index', $page['component']);
        $this->assertSame([$out->id], array_column($page['props']['outgoing'], 'id'));
        $this->assertSame([$in->id], array_column($page['props']['incoming'], 'id'));
        $this->assertSame([$boss->id], array_column($page['props']['eligibleDelegators'], 'id'));
        $this->assertContains('Vehicle requests', $page['props']['modulesHonoured']);
        $this->assertContains('Leave applications', $page['props']['modulesHonoured']);
        $this->assertNotContains('SCM packet signatures', $page['props']['modulesHonoured']);
        $this->assertSame([], $this->props($other, route('delegation.index'))['props']['outgoing']);
    }

    public function test_store_returns_201_and_pending_acceptance(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];

        $this->actingAs($boss)->postJson(route('delegation.requests.store'), $this->body($boss, $dep))
            ->assertCreated()->assertJsonPath('request.status', 'pending_acceptance')->assertJsonPath('request.so.number', 'SO-2026-014');

        $this->assertSame(1, DelegationRequest::count());
    }

    public function test_store_validation_errors_are_422_with_field_keys(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];

        $this->actingAs($boss)->postJson(route('delegation.requests.store'), $this->body($boss, $dep, ['ends_on' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_on']);
        $this->actingAs($boss)->postJson(route('delegation.requests.store'), $this->body($boss, $boss))
            ->assertUnprocessable()->assertJsonValidationErrors(['delegate_id']);
        $this->assertSame(0, DelegationRequest::count());
    }

    public function test_stranger_cannot_view_request(): void
    {
        $r = $this->filedRequest();

        $this->actingAs($this->emp())->get(route('delegation.requests.show', $r))->assertForbidden();
        $this->actingAs($r->delegator)->get(route('delegation.requests.show', $r))->assertOk();
        $this->actingAs($r->delegate)->get(route('delegation.requests.show', $r))->assertOk();
    }

    public function test_delegate_responds_and_others_cannot(): void
    {
        $r = $this->filedRequest();

        $this->actingAs($this->emp())->postJson(route('delegation.requests.respond', $r), ['accept' => true])->assertUnprocessable();
        $this->actingAs($r->delegate)->postJson(route('delegation.requests.respond', $r), ['accept' => true])
            ->assertOk()->assertJsonPath('request.status', 'pending_review');
    }

    public function test_non_admin_cannot_approve_return_reject_or_revoke(): void
    {
        $r = $this->acceptedRequest();

        foreach (['approve', 'return', 'reject', 'revoke'] as $verb) {
            $this->actingAs($r->delegator)->postJson(route("delegation.requests.$verb", $r), ['reason' => 'x', 'note' => 'x'])->assertForbidden();
        }
    }

    public function test_administrator_approves_and_the_delegation_is_in_force(): void
    {
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);

        $this->actingAs($this->admin())->postJson(route('delegation.requests.approve', $r), ['note' => 'OK'])
            ->assertOk()->assertJsonPath('request.status', 'approved');

        $this->assertSame(1, AccessDelegation::approvals()->inForce()->count());
    }

    public function test_approve_without_fresh_mfa_returns_428_for_an_enrolled_admin(): void
    {
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        $admin = $this->admin();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($admin);
        $mfa->confirmEnrollment($admin, (new Google2FA())->getCurrentOtp($setup['secret']));

        $this->actingAs($admin->fresh())->withSession(['mfa_verified_at' => now()->subHour()->toIso8601String(), 'mfa_fresh_at' => now()->subMinutes(30)->toIso8601String()])
            ->postJson(route('delegation.requests.approve', $r), [])->assertStatus(428)->assertJson(['mfa_step_up' => true]);

        $this->assertSame(0, AccessDelegation::approvals()->count());
    }

    public function test_delegate_picker_excludes_self_and_inactive(): void
    {
        $me = $this->emp(['name' => 'Aaron Me']);
        $ok = $this->emp(['name' => 'Aaron Active']);
        $this->emp(['name' => 'Aaron Gone', 'status' => 'inactive']);
        $this->emp(['name' => 'Aaron Student', 'account_type' => 'student']);

        $names = collect($this->actingAs($me)->getJson(route('delegation.employees', ['q' => 'Aaron']))->assertOk()->json('employees'))->pluck('name')->all();

        $this->assertSame(['Aaron Active'], $names);
    }

    public function test_secretary_gets_every_approver_in_the_delegator_picker(): void
    {
        $sec = $this->emp();
        $role = Role::firstOrCreate(['name' => 'Secretary']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'delegation.request.file_for_others'], ['module' => 'Delegation']));
        $sec->roles()->attach($role);
        [$a, $b] = [$this->approver(), $this->approver()];

        $page = $this->props($sec->fresh(), route('delegation.index'));

        $this->assertTrue($page['props']['canFileForOthers']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($page['props']['eligibleDelegators'], 'id'));
    }
}
