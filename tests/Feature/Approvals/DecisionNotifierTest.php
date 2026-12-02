<?php

namespace Tests\Feature\Approvals;

use App\Mail\ApprovalDecisionMail;
use App\Models\User;
use App\Services\Approvals\ApprovalDecisionNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DecisionNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_queues_one_mail_with_outcome_and_remarks(): void
    {
        $u = User::factory()->create();
        ApprovalDecisionNotifier::send($u, 'Leave Application', 'LV-1', 'declined', ['Days' => '2'], 'Not enough staff', 'https://x.test/l');

        Mail::assertQueued(ApprovalDecisionMail::class, function ($m) use ($u) {
            $html = $m->render();

            return $m->hasTo($u->email) && str_contains($html, 'declined') && str_contains($html, 'Not enough staff');
        });
    }

    public function test_nothing_without_a_recipient_or_when_switched_off(): void
    {
        ApprovalDecisionNotifier::send(null, 'Leave Application', 'LV-1', 'approved');
        config(['approvals.emails_enabled' => false]);
        ApprovalDecisionNotifier::send(User::factory()->create(), 'Leave Application', 'LV-1', 'approved');
        Mail::assertNothingQueued();
    }

    public function test_rolled_back_decision_sends_nothing(): void
    {
        $u = User::factory()->create();
        try {
            DB::transaction(function () use ($u) {
                ApprovalDecisionNotifier::send($u, 'Leave Application', 'LV-1', 'approved');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        Mail::assertNothingQueued();
    }
}
