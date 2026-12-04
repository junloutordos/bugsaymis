<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalUnlockTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->cid = $this->cidChief();
    }

    private function approveQuarter($record, int $q)
    {
        $a = $this->svc->submit($record->fresh(), $q, $this->teacher, null);
        $this->svc->approve($a, $this->auh, null);
        $this->svc->approve($a->fresh(), $this->cid, null);

        return $a->fresh();
    }

    private function locked($record, int $q): bool
    {
        return (bool) ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $q)->value('is_locked');
    }

    public function test_only_an_approved_locked_quarter_can_be_unlocked_by_request(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->makeQuarter($record, 1);

        $this->expectException(HttpException::class);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'Typo in a score', null);   // never submitted
    }

    public function test_request_needs_a_reason_and_goes_through_the_same_chain(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);

        try {
            $this->svc->requestUnlock($record, 1, $this->teacher, '  ', null);
            $this->fail('reason required');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Wrong score for Juan', null);
        $this->assertSame(Approval::TYPE_UNLOCK, $u->type);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $u->status);
        $this->assertTrue($this->locked($record, 1));            // still locked while pending

        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $this->assertSame(Approval::STATUS_APPROVED, $u->fresh()->status);
        $this->assertFalse($this->locked($record, 1));           // reopened
    }

    public function test_declining_an_unlock_keeps_the_quarter_locked(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Reason', null);

        $this->svc->returnToTeacher($u, $this->auh, 'Not justified.');

        $this->assertSame(Approval::STATUS_RETURNED, $u->fresh()->status);
        $this->assertTrue($this->locked($record, 1));
    }

    public function test_resubmitting_after_an_approved_unlock_runs_the_full_chain_as_cycle_two(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Fix', null);
        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $b = $this->svc->submit($record->fresh(), 1, $this->teacher, null);

        $this->assertSame(2, $b->cycle);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $b->status);
        $this->assertTrue($this->locked($record, 1));
    }

    public function test_unlocking_q1_cascades_to_approved_q2_and_cancels_q3_in_review(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $this->approveQuarter($record, 2);
        $q3 = $this->svc->submit($record->fresh(), 3, $this->teacher, null);   // in review

        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Q1 correction', null);
        $this->assertSame([1, 2, 3], $u->cascade_quarters);

        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $this->assertFalse($this->locked($record, 1));
        $this->assertFalse($this->locked($record, 2));
        $this->assertFalse($this->locked($record, 3));
        $this->assertSame(Approval::STATUS_CANCELLED, $q3->fresh()->status);
        $this->assertSame('draft', $record->fresh()->status);
    }

    public function test_only_one_open_request_per_quarter(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'A', null);

        $this->expectException(HttpException::class);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'B', null);
    }

    public function test_a_second_unlock_after_a_resubmit_gets_its_own_cycle(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u1 = $this->svc->requestUnlock($record, 1, $this->teacher, 'First', null);
        $this->svc->approve($u1, $this->auh, null);
        $this->svc->approve($u1->fresh(), $this->cid, null);
        $this->approveQuarter($record, 1);                      // cycle 2 approved

        $u2 = $this->svc->requestUnlock($record, 1, $this->teacher, 'Second', null);

        $this->assertSame(2, $u2->cycle);
    }

    public function test_a_declined_request_can_be_filed_again_on_the_same_cycle(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u1 = $this->svc->requestUnlock($record, 1, $this->teacher, 'First try', null);
        $this->svc->returnToTeacher($u1, $this->auh, 'Add detail.');

        $u2 = $this->svc->requestUnlock($record, 1, $this->teacher, 'More detail', null);

        $this->assertNotSame($u1->cycle, $u2->cycle);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $u2->status);
    }

    public function test_admin_emergency_unlock_is_logged_cascades_and_needs_a_reason(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $admin = $this->adminUser();

        try {
            $this->svc->emergencyUnlock($record, 1, $admin, '', null);
            $this->fail('reason required');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        try {
            $this->svc->emergencyUnlock($record, 1, $this->teacher, 'because', null);
            $this->fail('admin only');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $row = $this->svc->emergencyUnlock($record, 1, $admin, 'Registrar deadline correction', null);

        $this->assertFalse($this->locked($record, 1));
        $this->assertSame('admin', $row->acting_as);
        $this->assertSame(Approval::TYPE_UNLOCK, $row->type);
        $this->assertSame(Approval::STATUS_APPROVED, $row->status);
        $this->assertSame('Registrar deadline correction', $row->reason);
    }

    public function test_reassigning_a_stranded_stage_changes_who_can_act(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $newAuh = User::factory()->create();
        $admin = $this->adminUser();

        $this->svc->reassign($a, 'auh', $newAuh, $admin);

        $this->assertSame($newAuh->id, (int) $a->fresh()->auh_user_id);
        $this->assertSame('auh', $this->svc->actingStage($a->fresh(), $newAuh));
        $this->assertNull($this->svc->actingStage($a->fresh(), $this->auh));
    }
}
