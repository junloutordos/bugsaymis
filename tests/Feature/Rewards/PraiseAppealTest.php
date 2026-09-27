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

class PraiseAppealTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function campusChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function systemChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function rejectedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-REJECTED-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED,
        ]);
    }

    public function test_can_file_a_campus_appeal_on_a_rejected_nomination(): void
    {
        $nomination = $this->rejectedNomination();
        $filer = User::factory()->create();

        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'The evaluation missed key evidence.', $filer);

        $this->assertSame('pending', $appeal->status);
        $this->assertSame('campus', $appeal->scope);
    }

    public function test_cannot_file_a_campus_appeal_on_a_non_rejected_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-APPROVED-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
    }

    public function test_cannot_file_a_second_pending_appeal_on_the_same_decision(): void
    {
        $nomination = $this->rejectedNomination();
        $filer = User::factory()->create();
        $this->workflow()->fileAppeal($nomination, 'campus', 'First appeal.', $filer);

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'campus', 'Second appeal.', $filer);
    }

    public function test_cannot_file_a_system_appeal_without_a_rejected_forward(): void
    {
        $nomination = $this->rejectedNomination();

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'system', 'Reason.', User::factory()->create());
    }

    public function test_can_file_a_system_appeal_when_the_forward_was_rejected(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SYSTEM-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $this->workflow()->decideSystemForward($forward, 'rejected', null, $this->systemChair());

        $appeal = $this->workflow()->fileAppeal($nomination->fresh(), 'system', 'Reason.', User::factory()->create());

        $this->assertSame('system', $appeal->scope);
    }

    public function test_denying_an_appeal_leaves_the_nomination_status_unchanged(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $decided = $this->workflow()->decideAppeal($appeal, 'denied', 'Original decision stands.', $chair);

        $this->assertSame('denied', $decided->status);
        $this->assertSame(PraiseNomination::STATUS_REJECTED, $nomination->fresh()->status);
    }

    public function test_granting_a_campus_appeal_on_a_rejected_nomination_reopens_it_to_evaluated(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $this->workflow()->decideAppeal($appeal, 'granted', null, $chair);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_granting_a_campus_appeal_on_a_screened_fail_nomination_reopens_it_to_submitted(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SCREENFAIL-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_FAIL]);
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $this->workflow()->decideAppeal($appeal, 'granted', null, $chair);

        $this->assertSame(PraiseNomination::STATUS_SUBMITTED, $nomination->fresh()->status);
    }

    public function test_granting_a_system_appeal_reopens_the_forward_to_submitted(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SYSTEM-GRANT-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $systemChair = $this->systemChair();
        $this->workflow()->decideSystemForward($forward, 'rejected', null, $systemChair);
        $appeal = $this->workflow()->fileAppeal($nomination->fresh(), 'system', 'Reason.', User::factory()->create());

        $this->workflow()->decideAppeal($appeal, 'granted', null, $systemChair);

        $this->assertSame('submitted', $forward->fresh()->status);
    }

    public function test_system_chair_cannot_decide_a_campus_appeal(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());

        $this->expectException(ValidationException::class);
        $this->workflow()->decideAppeal($appeal, 'denied', null, $this->systemChair());
    }
}
