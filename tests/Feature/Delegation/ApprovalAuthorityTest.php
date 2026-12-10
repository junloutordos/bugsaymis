<?php

namespace Tests\Feature\Delegation;

use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\DelegationAction;
use App\Models\User;
use App\Services\Delegation\ApprovalAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class ApprovalAuthorityTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private function authority(): ApprovalAuthority
    {
        return app(ApprovalAuthority::class);
    }

    private function delegation(User $delegator, User $delegate, array $over = []): AccessDelegation
    {
        $d = AccessDelegation::create($over + [
            'delegator_id' => $delegator->id, 'delegate_id' => $delegate->id, 'modules' => ['approvals'], 'kind' => 'approvals',
            'so_number' => 'SO-2026-014', 'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'status' => 'active',
        ]);
        app(\App\Services\Rbac\DelegationService::class)->flush();

        return $d;
    }

    public function test_delegate_gets_delegated_capacity_only_while_in_force(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];

        $scheduled = $this->delegation($boss, $dep, ['starts_on' => now()->addDays(2)->toDateString(), 'ends_on' => now()->addDays(6)->toDateString()]);
        $this->assertSame('none', $this->authority()->capacityFor($dep, $boss->id)['capacity'], 'not started yet');

        $scheduled->update(['starts_on' => now()->subDays(3)->toDateString(), 'ends_on' => now()->subDay()->toDateString()]);
        app(\App\Services\Rbac\DelegationService::class)->flush();
        $this->assertSame('none', $this->authority()->capacityFor($dep, $boss->id)['capacity'], 'already expired');

        $scheduled->update(['ends_on' => now()->addDay()->toDateString()]);
        app(\App\Services\Rbac\DelegationService::class)->flush();
        $cap = $this->authority()->capacityFor($dep, $boss->id);
        $this->assertSame('delegated', $cap['capacity']);
        $this->assertSame($scheduled->id, $cap['delegation']->id);
    }

    public function test_module_delegations_do_not_grant_approval_authority(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $this->delegation($boss, $dep, ['modules' => ['class_records'], 'kind' => 'module']);

        $this->assertSame('none', $this->authority()->capacityFor($dep, $boss->id)['capacity']);
        $this->assertSame([], $this->authority()->actingForIds($dep));
    }

    public function test_own_authority_wins(): void
    {
        $boss = $this->approver();

        $cap = $this->authority()->capacityFor($boss, $boss->id);

        $this->assertSame('own', $cap['capacity']);
        $this->assertNull($cap['delegation']);
    }

    public function test_delegate_cannot_approve_own_request(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $this->delegation($boss, $dep);

        $this->assertSame('none', $this->authority()->capacityFor($dep, $boss->id, $dep->id)['capacity']);
        $this->assertSame('delegated', $this->authority()->capacityFor($dep, $boss->id, $this->emp()->id)['capacity']);
    }

    public function test_not_transitive(): void
    {
        [$a, $b, $c] = [$this->approver(), $this->approver(), $this->emp()];
        $this->delegation($a, $b);
        $this->delegation($b, $c);

        $this->assertSame('delegated', $this->authority()->capacityFor($c, $b->id)['capacity']);
        $this->assertSame('none', $this->authority()->capacityFor($c, $a->id)['capacity']);
        $this->assertSame([$b->id], $this->authority()->actingForIds($c));
    }

    public function test_pause_switch_suspends_delegators_own_capacity(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $this->delegation($boss, $dep, ['pause_delegator' => true]);

        $this->assertSame('none', $this->authority()->capacityFor($boss, $boss->id)['capacity']);
        $this->assertSame('delegated', $this->authority()->capacityFor($dep, $boss->id)['capacity']);
    }

    public function test_without_pause_both_may_act(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $this->delegation($boss, $dep);

        $this->assertSame('own', $this->authority()->capacityFor($boss, $boss->id)['capacity']);
        $this->assertSame('delegated', $this->authority()->capacityFor($dep, $boss->id)['capacity']);
    }

    public function test_record_writes_ledger_row_and_audit(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $d = $this->delegation($boss, $dep);
        $subject = $this->emp(); // any model works as the subject

        $row = $this->authority()->record($dep, $d, 'approve', $subject, 'Leave of Ana Cruz', 'division_chief');

        $this->assertInstanceOf(DelegationAction::class, $row);
        $this->assertSame([$d->id, $dep->id, $boss->id, 'approve', User::class, $subject->id, 'Leave of Ana Cruz', 'division_chief'],
            [$row->delegation_id, $row->delegate_id, $row->delegator_id, $row->action, $row->subject_type, $row->subject_id, $row->subject_label, $row->stage]);
        $this->assertTrue(AuditLog::where('action', 'delegation.acted')->where('user_id', $dep->id)->exists());
    }

    public function test_signature_meta_has_on_behalf_of_and_so_number(): void
    {
        [$boss, $dep] = [$this->approver(), $this->emp()];
        $d = $this->delegation($boss, $dep);

        $this->assertSame([
            'on_behalf_of' => $boss->id, 'on_behalf_of_name' => $boss->name, 'delegation_id' => $d->id, 'so_number' => 'SO-2026-014',
        ], $this->authority()->signatureMeta($d));
    }
}
