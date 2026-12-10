<?php

namespace Tests\Feature\Delegation;

use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\DelegationAction;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use App\Services\Delegation\DelegationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\Support\AssumesSignerPin;
use Tests\TestCase;

/** A delegate covers a Unit Head / ACIDAA / CID Chief on the quarter grade approvals, signing as themselves. */
class ClassRecordQuarterDelegationTest extends TestCase
{
    use AssumesSignerPin, BuildsClassRecordWorld, DelegationFixtures, RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $acidaa;
    private User $delegate;
    private Approval $approval;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['class_record_quarters']]);
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->acidaa = $this->makeAcidaa();
        $this->delegate = $this->emp();
        $this->approval = $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);
    }

    private function cover(User $delegator, ?User $delegate = null): void
    {
        $r = $this->acceptedRequest($delegator, $delegate ?? $this->delegate, ['starts' => now()->toDateString()]);
        app(DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegate_signs_at_the_unit_head_stage_as_themselves(): void
    {
        $this->cover($this->auh);

        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve");

        $a = $this->approval->fresh();
        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $a->status);
        $this->assertSame($this->delegate->id, (int) $a->auh_by_id);
        $this->assertDatabaseHas('digital_signatures', ['signer_id' => $this->delegate->id]);
        $this->assertSame(1, DelegationAction::where('delegate_id', $this->delegate->id)->where('action', 'approved')->count());
    }

    public function test_delegate_returns_it_to_the_teacher(): void
    {
        $this->cover($this->auh);

        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/decline", ['reason' => 'Scores incomplete']);

        $this->assertNotSame(Approval::STATUS_AWAITING_AUH, $this->approval->fresh()->status);
        $this->assertSame(1, DelegationAction::where('action', 'declined')->count());
    }

    public function test_a_unit_head_delegate_cannot_act_at_the_next_stage(): void
    {
        $this->cover($this->auh);
        $this->svc->approve($this->approval, $this->auh, null);   // now waiting on ACIDAA

        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve")->assertForbidden();
    }

    public function test_the_teacher_cannot_approve_their_own_grades_by_proxy(): void
    {
        $this->cover($this->auh, $this->teacher);

        $this->actingAs($this->teacher)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve")->assertForbidden();
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $this->approval->fresh()->status);
    }

    public function test_the_delegate_sees_the_unit_heads_items_tagged_and_the_teacher_does_not(): void
    {
        $this->cover($this->auh);

        $tab = collect((new \App\Services\ApprovalInboxService($this->delegate))->getPendingItems())->firstWhere('type', 'class_record_quarters');

        $this->assertSame([$this->approval->id], array_column($tab['items'], 'id'));
        $this->assertSame($this->auh->id, $tab['items'][0]['delegated_for']['id']);
    }

    public function test_one_person_covering_two_stages_cannot_sign_both(): void
    {
        $this->cover($this->auh);
        $this->cover($this->acidaa);   // the same delegate covers the next stage too

        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve");
        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $this->approval->fresh()->status);

        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve")->assertForbidden();
        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $this->approval->fresh()->status);
    }

    public function test_uncovered_person_is_refused(): void
    {
        $this->actingAs($this->delegate)->postJson("/inbox/class_record_quarters/{$this->approval->id}/approve")->assertForbidden();
    }
}
