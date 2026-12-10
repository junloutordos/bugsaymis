<?php

namespace Tests\Feature\Delegation;

use App\Mail\ApprovalDecisionMail;
use App\Models\DelegationRequest;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

class DelegationNotifierTest extends TestCase
{
    use DelegationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEvidence();
        Mail::fake();
    }

    private function mailedTo($user): bool
    {
        return Mail::queued(ApprovalDecisionMail::class, fn ($m) => $m->hasTo($user->email))->isNotEmpty();
    }

    public function test_delegate_is_notified_on_filing(): void
    {
        $r = $this->filedRequest();

        $this->assertSame(1, $r->delegate->notifications()->count());
        $this->assertTrue($this->mailedTo($r->delegate));
    }

    public function test_administrators_notified_in_app_when_pending_review(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest();

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertFalse($this->mailedTo($admin), 'the Approvals Inbox email already covers admins');
        $this->assertSame(1, $r->delegator->notifications()->count(), 'the approver (who filed it) hears that the delegate accepted');
    }

    public function test_approval_notifies_delegator_and_delegate(): void
    {
        $admin = $this->admin();
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        Mail::fake();

        app(DelegationRequestService::class)->approve($admin, $r, 'Verified');

        $this->assertTrue($this->mailedTo($r->delegator));
        $this->assertTrue($this->mailedTo($r->delegate));
    }

    public function test_decline_return_and_revoke_reach_the_right_people(): void
    {
        $admin = $this->admin();
        $svc = app(DelegationRequestService::class);

        $declined = $svc->respond(($d = $this->filedRequest())->delegate, $d, false, 'Away too');
        $this->assertTrue($this->mailedTo($declined->delegator));

        $returned = $svc->returnForRevision($admin, $this->acceptedRequest(), 'Scan unreadable');
        $this->assertTrue($this->mailedTo($returned->filer));

        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString()]);
        $svc->approve($admin, $r, null);
        Mail::fake();
        $svc->revoke($admin, $r->fresh(), 'Back early');
        $this->assertTrue($this->mailedTo($r->delegate));
        $this->assertTrue($this->mailedTo($r->delegator));
    }

    public function test_expiry_warning_sent_once_three_days_before(): void
    {
        $admin = $this->admin();
        $svc = app(DelegationRequestService::class);
        $r = $this->acceptedRequest(null, null, ['starts' => now()->toDateString(), 'ends' => now()->addDays(3)->toDateString()]);
        $svc->approve($admin, $r, null);
        Mail::fake();

        $this->assertSame(1, $svc->expiryWarnings());
        $this->assertSame(0, $svc->expiryWarnings());
        $this->assertTrue($this->mailedTo($r->delegate));
        $this->assertContains('expiring_warned', $r->events()->pluck('event')->all());
    }

    public function test_a_failing_notification_never_breaks_the_workflow(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $r = $this->filedRequest();

        $this->assertSame(DelegationRequest::STATUS_PENDING_ACCEPTANCE, $r->status);
    }
}
