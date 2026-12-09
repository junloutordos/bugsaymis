<?php

namespace Tests\Feature\Delegation;

use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\DelegationRequest;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegationDecisionTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    private DelegationRequestService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        $this->svc = app(DelegationRequestService::class);
    }

    private function assertRefused(callable $fn, ?string $field = null): void
    {
        try {
            $fn();
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $field && $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_only_named_delegate_can_respond(): void
    {
        $r = $this->filedRequest();

        $this->assertRefused(fn () => $this->svc->respond($this->emp(), $r, true, null), 'request');
        $this->assertRefused(fn () => $this->svc->respond($r->delegator, $r, true, null), 'request');
    }

    public function test_accept_moves_to_pending_review_decline_rejects(): void
    {
        $accepted = $this->svc->respond(($r = $this->filedRequest())->delegate, $r, true, null);
        $this->assertSame(DelegationRequest::STATUS_PENDING_REVIEW, $accepted->status);
        $this->assertNotNull($accepted->delegate_responded_at);

        $declined = $this->svc->respond(($r2 = $this->filedRequest())->delegate, $r2, false, 'I will be away too');
        $this->assertSame(DelegationRequest::STATUS_REJECTED, $declined->status);
        $this->assertSame('I will be away too', $declined->delegate_response_note);
    }

    public function test_declining_requires_a_reason(): void
    {
        $r = $this->filedRequest();

        $this->assertRefused(fn () => $this->svc->respond($r->delegate, $r, false, ' '), 'note');
    }

    public function test_approve_creates_in_force_approvals_delegation_with_so_number(): void
    {
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString(), 'pause' => true]);
        $admin = $this->admin();

        $d = $this->svc->approve($admin, $r, 'Verified against the SO');

        $this->assertSame('approvals', $d->kind);
        $this->assertSame(['approvals'], $d->modules);
        $this->assertSame('SO-2026-014', $d->so_number);
        $this->assertTrue($d->pause_delegator);
        $this->assertSame($r->id, $d->request_id);
        $this->assertTrue($d->isInForce());
        $this->assertSame([$r->delegator_id], $r->delegate->coveredUserIds('approvals'));
        $r->refresh();
        $this->assertSame(DelegationRequest::STATUS_APPROVED, $r->status);
        $this->assertSame($d->id, $r->delegation_id);
        $this->assertSame($admin->id, $r->decided_by);
    }

    public function test_approve_requires_administrator(): void
    {
        $r = $this->acceptedRequest();

        $this->assertRefused(fn () => $this->svc->approve($this->approver(), $r, null), 'request');
        $this->assertSame(0, AccessDelegation::approvals()->count());
    }

    public function test_cannot_approve_before_the_delegate_accepted(): void
    {
        $r = $this->filedRequest();

        $this->assertRefused(fn () => $this->svc->approve($this->admin(), $r, null), 'request');
    }

    public function test_cannot_approve_twice_or_after_cancel(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest();
        $this->svc->approve($admin, $r, null);

        $this->assertRefused(fn () => $this->svc->approve($admin, $r->fresh(), null), 'request');
        $this->assertSame(1, AccessDelegation::approvals()->count());

        $r2 = $this->acceptedRequest();
        $this->svc->cancel($r2->delegator, $r2);
        $this->assertRefused(fn () => $this->svc->approve($admin, $r2->fresh(), null), 'request');
        $this->assertSame(1, AccessDelegation::approvals()->count());
    }

    public function test_cannot_approve_when_end_date_already_passed(): void
    {
        $r = $this->acceptedRequest();
        $r->forceFill(['starts_on' => now()->subDays(6)->toDateString(), 'ends_on' => now()->subDay()->toDateString()])->save();

        $this->assertRefused(fn () => $this->svc->approve($this->admin(), $r->fresh(), null), 'request');
        $this->assertSame(0, AccessDelegation::approvals()->count());
    }

    public function test_cancel_is_for_the_filer_or_delegator_only(): void
    {
        $r = $this->filedRequest();

        $this->assertRefused(fn () => $this->svc->cancel($this->emp(), $r), 'request');
        $this->assertSame(DelegationRequest::STATUS_CANCELLED, $this->svc->cancel($r->delegator, $r)->status);
    }

    public function test_return_and_reject_require_reason(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest();

        $this->assertRefused(fn () => $this->svc->returnForRevision($admin, $r, ''), 'reason');
        $this->assertRefused(fn () => $this->svc->reject($admin, $r, ' '), 'reason');
        $this->assertSame(DelegationRequest::STATUS_RETURNED, $this->svc->returnForRevision($admin, $r, 'SO scan unreadable')->status);
        $this->assertSame(DelegationRequest::STATUS_REJECTED, $this->svc->reject($admin, $this->acceptedRequest(), 'No SO issued')->status);
    }

    public function test_revoke_ends_delegation_immediately(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        $d = $this->svc->approve($admin, $r, null);
        $this->assertSame([$r->delegator_id], $r->delegate->coveredUserIds('approvals'));

        $revoked = $this->svc->revoke($admin, $r->fresh(), 'Approver returned early');

        $this->assertSame(DelegationRequest::STATUS_REVOKED, $revoked->status);
        $this->assertSame('ended', $d->fresh()->status);
        $this->assertSame([], $r->delegate->fresh()->coveredUserIds('approvals'));
        $this->assertRefused(fn () => $this->svc->revoke($admin, $revoked, 'again'), 'request');
    }

    public function test_expire_command_marks_expired_and_is_idempotent(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString(), 'ends' => now()->addDay()->toDateString()]);
        $d = $this->svc->approve($admin, $r, null);
        $this->travel(3)->days();

        $this->assertSame(1, $this->svc->expireDue());
        $this->assertSame(0, $this->svc->expireDue());

        $this->assertSame(DelegationRequest::STATUS_EXPIRED, $r->fresh()->status);
        $this->assertSame('ended', $d->fresh()->status);
        $this->artisan('delegation:expire')->assertSuccessful();
    }

    public function test_every_transition_writes_event_and_audit_row(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        $this->svc->approve($admin, $r, null);
        $this->svc->revoke($admin, $r->fresh(), 'done');

        $this->assertSame(['filed', 'accepted', 'approved', 'revoked'], $r->events()->pluck('event')->all());
        foreach (['request_accepted', 'request_approved', 'request_revoked'] as $action) {
            $this->assertTrue(AuditLog::where('action', 'delegation.'.$action)->where('auditable_id', $r->id)->exists(), $action);
        }
    }
}
