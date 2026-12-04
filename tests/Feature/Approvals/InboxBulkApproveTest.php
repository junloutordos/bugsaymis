<?php

namespace Tests\Feature\Approvals;

use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/** Generic one-type, one-PIN bulk approve in the Approvals Inbox (exercised through the ILA compliance summaries). */
class InboxBulkApproveTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private User $acidaa;
    private User $cid;
    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
        $this->director = User::factory()->create();
        $this->director->roles()->attach(Role::firstOrCreate(['name' => 'OCD'])->id);
    }

    private function summary(string $status, int $sectionId): IlaComplianceSummary
    {
        return IlaComplianceSummary::create([
            'school_year_id' => $this->sy->id, 'section_id' => $sectionId, 'quarter' => 1, 'status' => $status, 'cycle' => 1,
            'snapshot' => ['rows' => []], 'prepared_by_id' => $this->acidaa->id, 'prepared_at' => now(),
        ]);
    }

    private function bulk(User $user, array $body)
    {
        return $this->actingAs($user)->postJson('/inbox/bulk-approve', $body + ['type' => 'ila_compliance_summaries']);
    }

    public function test_one_request_approves_every_selected_item_and_reports_the_ones_it_cannot(): void
    {
        $a = $this->summary(IlaComplianceSummary::STATUS_AWAITING_CID, 901);
        $b = $this->summary(IlaComplianceSummary::STATUS_AWAITING_CID, 902);
        $wrongStage = $this->summary(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, 903);   // the CID Chief has no authority here

        $res = $this->bulk($this->cid, ['ids' => [$a->id, $b->id, $wrongStage->id, 999999]])->assertOk();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $res->json('approved'));
        $this->assertEqualsCanonicalizing([$wrongStage->id, 999999], array_column($res->json('skipped'), 'id'));
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $a->fresh()->status);
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $b->fresh()->status);
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $wrongStage->fresh()->status);
        $this->assertDatabaseCount('digital_signatures', 2);
    }

    public function test_the_handlers_flash_message_does_not_leak_to_the_next_page(): void
    {
        $a = $this->summary(IlaComplianceSummary::STATUS_AWAITING_CID, 901);

        $this->bulk($this->cid, ['ids' => [$a->id]])->assertOk()->assertSessionMissing('success');
    }

    public function test_a_wrong_pin_is_rejected_once_and_nothing_is_approved(): void
    {
        $this->cid->forceFill(['signature_pin' => '123456'])->save();
        $a = $this->summary(IlaComplianceSummary::STATUS_AWAITING_CID, 901);

        $this->bulk($this->cid, ['ids' => [$a->id], 'pin' => '000000'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_CID, $a->fresh()->status);

        $this->bulk($this->cid, ['ids' => [$a->id], 'pin' => '123456'])->assertOk();
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_DIRECTOR, $a->fresh()->status);
    }

    public function test_the_batch_is_capped_and_the_type_must_be_known(): void
    {
        $this->bulk($this->cid, ['ids' => range(1, 51)])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->bulk($this->cid, ['ids' => [1], 'type' => 'not_a_type'])->assertStatus(422)->assertJsonValidationErrors('type');
    }

    public function test_someone_who_is_not_an_approver_is_refused(): void
    {
        $a = $this->summary(IlaComplianceSummary::STATUS_AWAITING_CID, 901);

        $this->bulk(User::factory()->create(), ['ids' => [$a->id]])->assertForbidden();
        $this->assertSame(IlaComplianceSummary::STATUS_AWAITING_CID, $a->fresh()->status);
    }
}
