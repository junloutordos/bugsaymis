<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PraiseSystemForwardTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
    }

    private function campusChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function campusSecretariat(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Secretariat', 'is_secretariat' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function systemChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    public function test_chair_can_forward_an_approved_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->campusChair();

        $forward = $this->workflow()->forwardToSystem($nomination, $chair);

        $this->assertSame('submitted', $forward->status);
        $this->assertSame($chair->id, $forward->forwarded_by);
    }

    public function test_secretariat_can_forward_an_approved_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $secretariat = $this->campusSecretariat();

        $forward = $this->workflow()->forwardToSystem($nomination, $secretariat);

        $this->assertSame($secretariat->id, $forward->forwarded_by);
    }

    public function test_plain_committee_member_cannot_forward(): void
    {
        $nomination = $this->approvedNomination();
        $plainMember = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $plainMember->id, 'level' => 'campus', 'seat' => 'Member', 'active_from' => now()->subMonth()->toDateString()]);

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination, $plainMember);
    }

    public function test_cannot_forward_a_nomination_that_is_not_approved(): void
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-NOT-APPROVED-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED]);
        $chair = $this->campusChair();

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination, $chair);
    }

    public function test_cannot_forward_the_same_nomination_twice(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->campusChair();
        $this->workflow()->forwardToSystem($nomination, $chair);

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination->fresh(), $chair);
    }

    public function test_system_chair_can_decide_a_forward(): void
    {
        $nomination = $this->approvedNomination();
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $systemChair = $this->systemChair();

        $decided = $this->workflow()->decideSystemForward($forward, 'approved', 'Well deserved.', $systemChair);

        $this->assertSame('approved', $decided->status);
        $this->assertSame($systemChair->id, $decided->decided_by);
        $this->assertSame(PraiseNomination::STATUS_APPROVED, $nomination->fresh()->status, 'the campus-level status must never change');
    }

    public function test_campus_chair_cannot_decide_a_system_forward(): void
    {
        $nomination = $this->approvedNomination();
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $campusChair = $this->campusChair();

        $this->expectException(ValidationException::class);
        $this->workflow()->decideSystemForward($forward, 'approved', null, $campusChair);
    }
}
