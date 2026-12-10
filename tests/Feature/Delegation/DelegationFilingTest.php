<?php

namespace Tests\Feature\Delegation;

use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\DelegationRequest;
use App\Models\Division;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Delegation\DelegationRequestService;
use App\Services\Delegation\SpecialOrderEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DelegationFilingTest extends TestCase
{
    use RefreshDatabase;

    private DelegationRequestService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        // Evidence is covered by SpecialOrderEvidenceTest; here it only records the call.
        $this->app->bind(SpecialOrderEvidence::class, fn () => new class extends SpecialOrderEvidence {
            public function attach(DelegationRequest $r, array $so): void
            {
                $r->forceFill(['so_source' => $so['source'], 'so_number' => $so['number'] ?? 'SO-TEST'])->save();
            }
        });
        $this->svc = app(DelegationRequestService::class);
    }

    private function emp(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['account_type' => 'employee', 'status' => 'active']);
    }

    private function approver(): User
    {
        $u = $this->emp();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief']));

        return $u->fresh();
    }

    private function file(?User $filer, User $delegator, User $delegate, array $over = []): DelegationRequest
    {
        $a = $over + ['starts' => now()->addDay()->toDateString(), 'ends' => now()->addDays(10)->toDateString(), 'pause' => false];

        return $this->svc->file($filer ?? $delegator, $delegator, $delegate, $a['starts'], $a['ends'], 'On leave', $a['pause'], ['source' => 'upload', 'number' => 'SO-2026-014']);
    }

    private function assertRejected(callable $fn, string $field): void
    {
        $before = DelegationRequest::count();
        try {
            $fn();
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame($before, DelegationRequest::count(), 'nothing may be written');
    }

    public function test_approver_can_file_for_self(): void
    {
        [$boss, $deputy] = [$this->approver(), $this->emp()];

        $r = $this->file(null, $boss, $deputy);

        $this->assertSame(DelegationRequest::STATUS_PENDING_ACCEPTANCE, $r->status);
        $this->assertMatchesRegularExpression('/^DOA-\d{4}-\d{4}$/', $r->request_no);
        $this->assertSame($boss->id, $r->filed_by);
    }

    public function test_secretary_with_permission_can_file_for_approver(): void
    {
        [$boss, $deputy, $sec] = [$this->approver(), $this->emp(), $this->emp()];
        $role = Role::firstOrCreate(['name' => 'Secretary']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'delegation.request.file_for_others'], ['module' => 'Delegation']));
        $sec->roles()->attach($role);

        $r = $this->file($sec->fresh(), $boss, $deputy);

        $this->assertSame($sec->id, $r->filed_by);
        $this->assertSame($boss->id, $r->delegator_id);
    }

    public function test_someone_without_permission_cannot_file_for_another_approver(): void
    {
        [$boss, $deputy, $stranger] = [$this->approver(), $this->emp(), $this->emp()];

        $this->assertRejected(fn () => $this->file($stranger, $boss, $deputy), 'delegator_id');
    }

    public function test_non_approver_cannot_be_a_delegator(): void
    {
        [$plain, $deputy] = [$this->emp(), $this->emp()];

        $this->assertRejected(fn () => $this->file(null, $plain, $deputy), 'delegator_id');
    }

    public function test_division_chief_by_structure_is_an_approver(): void
    {
        [$chief, $deputy] = [$this->emp(), $this->emp()];
        Division::factory()->create(['division_chief_id' => $chief->id]);

        $this->assertSame($chief->id, $this->file(null, $chief, $deputy)->delegator_id);
    }

    public function test_delegator_cannot_equal_delegate(): void
    {
        $boss = $this->approver();

        $this->assertRejected(fn () => $this->file(null, $boss, $boss), 'delegate_id');
    }

    public function test_administrator_cannot_be_a_delegator(): void
    {
        [$admin, $deputy] = [$this->approver(), $this->emp()];
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        $this->assertRejected(fn () => $this->file(null, $admin->fresh(), $deputy), 'delegator_id');
    }

    public function test_inactive_users_are_rejected(): void
    {
        [$boss, $gone] = [$this->approver(), $this->emp(['status' => 'inactive'])];

        $this->assertRejected(fn () => $this->file(null, $boss, $gone), 'delegate_id');
    }

    public function test_end_date_must_exist_and_not_precede_start(): void
    {
        [$boss, $deputy] = [$this->approver(), $this->emp()];

        $this->assertRejected(fn () => $this->file(null, $boss, $deputy, ['ends' => '']), 'ends_on');
        $this->assertRejected(fn () => $this->file(null, $boss, $deputy, ['starts' => now()->addDays(5)->toDateString(), 'ends' => now()->addDays(2)->toDateString()]), 'ends_on');
    }

    public function test_start_date_cannot_be_in_the_past(): void
    {
        [$boss, $deputy] = [$this->approver(), $this->emp()];

        $this->assertRejected(fn () => $this->file(null, $boss, $deputy, ['starts' => now()->subDay()->toDateString()]), 'starts_on');
    }

    public function test_only_one_open_request_or_delegation_per_delegator(): void
    {
        [$boss, $a, $b] = [$this->approver(), $this->emp(), $this->emp()];
        $this->file(null, $boss, $a);

        $this->assertRejected(fn () => $this->file(null, $boss, $b), 'delegate_id');
    }

    public function test_an_in_force_approvals_delegation_blocks_a_new_request(): void
    {
        [$boss, $a, $b] = [$this->approver(), $this->emp(), $this->emp()];
        AccessDelegation::create([
            'delegator_id' => $boss->id, 'delegate_id' => $a->id, 'modules' => ['approvals'], 'kind' => 'approvals',
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(3)->toDateString(), 'status' => 'active',
        ]);

        $this->assertRejected(fn () => $this->file(null, $boss, $b, ['starts' => now()->addDay()->toDateString()]), 'delegate_id');
    }

    public function test_filing_writes_event_and_audit_row(): void
    {
        [$boss, $deputy] = [$this->approver(), $this->emp()];

        $r = $this->file(null, $boss, $deputy);

        $this->assertSame(['filed'], $r->events()->pluck('event')->all());
        $this->assertTrue(AuditLog::where('action', 'delegation.request_filed')->where('auditable_id', $r->id)->exists());
    }
}
