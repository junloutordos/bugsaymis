<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/** Regression tests for the whole-branch review's Critical/Important findings. */
class QuarterApprovalReviewFixesTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
    }

    private function approveAll($a, ...$people): void
    {
        foreach ($people as $p) {
            $this->svc->approve($a->fresh(), $p, null);
        }
    }

    // ── #1 a CID Chief (who holds class-records.admin) is not an all-stage signer ──────────────

    public function test_a_cid_chief_with_the_seeded_admin_permission_cannot_sign_the_unit_head_or_acidaa_stage(): void
    {
        $cid = $this->seededCidChief();
        $acidaa = $this->makeAcidaa();
        $a = $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);

        $this->assertNull($this->svc->actingStage($a, $cid));            // awaiting_auh
        $this->svc->approve($a, $this->auh, null);
        $this->assertNull($this->svc->actingStage($a->fresh(), $cid));   // awaiting_acidaa
        $this->svc->approve($a->fresh(), $acidaa, null);
        $this->assertSame('cid', $this->svc->actingStage($a->fresh(), $cid));   // their own stage
    }

    public function test_a_cid_chief_cannot_approve_a_record_they_teach(): void
    {
        $cidTeacher = $this->seededCidChief();
        $head = $this->unitHeadFor($cidTeacher);
        $a = $this->svc->submit($this->makeRecord($cidTeacher), 1, $cidTeacher, null);
        $this->svc->approve($a, $head, null);

        $this->assertNull($this->svc->actingStage($a->fresh(), $cidTeacher));
        $this->expectException(HttpException::class);
        $this->svc->approve($a->fresh(), $cidTeacher, null);
    }

    public function test_a_cid_chief_who_is_also_the_unit_head_cannot_do_both_stages_even_with_the_admin_permission(): void
    {
        $head = $this->seededCidChief();
        $office = \App\Models\Office::create(['name' => 'U'.uniqid(), 'unit_head' => $head->id]);
        $this->teacher->forceFill(['office_id' => $office->id])->save();
        $a = $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);

        $this->svc->approve($a, $head, null);

        $this->assertNull($this->svc->actingStage($a->fresh(), $head));
    }

    public function test_a_cid_chief_is_not_offered_submit_or_unlock_request_on_other_teachers_records(): void
    {
        $cid = $this->seededCidChief();
        $record = $this->makeRecord($this->teacher);

        $q1 = $this->svc->panel($record, $cid)['quarters'][1];

        $this->assertFalse($q1['can_submit']);
        $this->expectException(HttpException::class);
        $this->svc->submit($record, 1, $cid, null);
    }

    public function test_the_administrator_role_can_still_act_on_any_stage(): void
    {
        $a = $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);
        $super = $this->superAdmin();

        $this->svc->approve($a, $super, null);

        $this->assertSame('admin', $a->fresh()->acting_as);
    }

    // ── #2 a quarter locked by the old Lock button can still be submitted ──────────────────────

    public function test_a_quarter_locked_under_the_old_flow_can_be_submitted(): void
    {
        $record = $this->makeRecord($this->teacher);
        $quarter = $this->makeQuarter($record, 1);
        $quarter->update(['is_locked' => true, 'locked_at' => now()]);

        $q1 = $this->svc->panel($record, $this->teacher)['quarters'][1];
        $this->assertTrue($q1['can_submit']);

        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $a->status);
        $this->assertTrue((bool) $quarter->fresh()->is_locked);
    }

    public function test_an_approved_locked_quarter_still_cannot_be_submitted_again(): void
    {
        $record = $this->makeRecord($this->teacher);
        $cid = $this->cidChief();
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approveAll($a, $this->auh, $cid);

        $this->expectException(HttpException::class);
        $this->svc->submit($record->fresh(), 1, $this->teacher, null);
    }

    // ── #3 backfilled (legacy) records print the right signatures ──────────────────────────────

    private function legacyRecord(): ClassRecord
    {
        $record = $this->makeRecord($this->teacher, status: 'submitted');
        $record->update(['submitted_at' => now()->subDay(), 'auh_checked_at' => now(), 'auh_checked_by_id' => $this->auh->id]);
        $sig = app(\App\Services\DigitalSignatureService::class);
        $sig->sign($this->teacher, ClassRecord::class, $record->id, 'Class Record', 'x', ['stage' => 'teacher_submission']);
        $sig->sign($this->auh, ClassRecord::class, $record->id, 'Class Record', 'x', ['stage' => 'auh_check']);
        $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);

        return $record->fresh();
    }

    private function footerRows(ClassRecord $record, int $q): array
    {
        $quarter = ClassRecordQuarter::firstOrCreate(['class_record_id' => $record->id, 'quarter' => $q], ['is_locked' => false]);

        return collect(app(ClassRecordFooterBuilder::class)->build($record->fresh(), $quarter->fresh())['signatories'])->keyBy('key')->all();
    }

    public function test_a_legacy_q1_that_finishes_in_the_new_flow_prints_the_final_signature(): void
    {
        $cid = $this->cidChief();
        $record = $this->legacyRecord();
        $a = Approval::where('class_record_id', $record->id)->first();
        $this->svc->approve($a, $cid, null);

        $rows = $this->footerRows($record, 1);

        $this->assertTrue($rows['prepared']['signed']);    // from the old record-level signature
        $this->assertTrue($rows['auh']['signed']);
        $this->assertTrue($rows['cid']['signed']);         // from the new approval
    }

    public function test_the_other_quarters_of_a_legacy_record_print_unsigned(): void
    {
        $record = $this->legacyRecord();

        $rows = $this->footerRows($record, 2);

        foreach ($rows as $row) {
            $this->assertFalse($row['signed'], $row['key']);
        }
    }

    public function test_a_legacy_q1_that_is_returned_stops_printing_old_signatures(): void
    {
        $record = $this->legacyRecord();
        $a = Approval::where('class_record_id', $record->id)->first();
        $this->svc->returnToTeacher($a, $this->superAdmin(), 'Redo');

        foreach ($this->footerRows($record, 1) as $row) {
            $this->assertFalse($row['signed'], $row['key']);
        }
    }

    // ── #4 / #5 unlock cascade and open unlock requests ────────────────────────────────────────

    public function test_a_later_quarter_approved_while_an_unlock_is_pending_is_reopened_with_it(): void
    {
        $cid = $this->cidChief();
        $record = $this->makeRecord($this->teacher);
        $q1 = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approveAll($q1, $this->auh, $cid);
        $u = $this->svc->requestUnlock($record->fresh(), 1, $this->teacher, 'Fix a Q1 score', null);
        $this->assertSame([1], $u->cascade_quarters);                     // Q2 was still a draft

        $q2 = $this->svc->submit($record->fresh(), 2, $this->teacher, null);
        $this->approveAll($q2, $this->auh, $cid);                          // Q2 approved while Q1's unlock is pending
        $this->approveAll($u, $this->auh, $cid);

        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 2)->value('is_locked'));
    }

    public function test_an_open_unlock_request_is_closed_when_an_admin_unlocks_the_quarter_directly(): void
    {
        $cid = $this->cidChief();
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $this->approveAll($a, $this->auh, $cid);
        $u = $this->svc->requestUnlock($record->fresh(), 1, $this->teacher, 'Fix a score', null);

        $this->svc->emergencyUnlock($record->fresh(), 1, $this->adminUser(), 'Deadline today', null);

        $this->assertSame(Approval::STATUS_CANCELLED, $u->fresh()->status);
        $b = $this->svc->submit($record->fresh(), 1, $this->teacher, null);   // not blocked by the stale request
        $this->assertSame(2, $b->cycle);
    }

    public function test_an_unlock_request_for_a_quarter_reopened_by_a_cascade_is_closed(): void
    {
        $cid = $this->cidChief();
        $record = $this->makeRecord($this->teacher);
        foreach ([1, 2] as $q) {
            $a = $this->svc->submit($record->fresh(), $q, $this->teacher, null);
            $this->approveAll($a, $this->auh, $cid);
        }
        $u2 = $this->svc->requestUnlock($record->fresh(), 2, $this->teacher, 'Q2 fix', null);
        $u1 = $this->svc->requestUnlock($record->fresh(), 1, $this->teacher, 'Q1 fix', null);   // cascades over Q2

        $this->approveAll($u1, $this->auh, $cid);

        $this->assertSame(Approval::STATUS_CANCELLED, $u2->fresh()->status);
    }

    // ── #6 the inbox badge does not scale per approval; details load on demand ─────────────────

    public function test_the_pending_count_does_not_run_queries_per_approval(): void
    {
        $cid = $this->seededCidChief();
        $head = $this->unitHeadFor($t = User::factory()->create());
        $mk = function (User $t) use ($head, $cid) {
            $a = $this->svc->submit($this->makeRecord($t), 1, $t, null);
            $this->svc->approve($a, $head, null);
        };
        $mk($t);
        $mk($t);
        (new ApprovalInboxService($cid))->totalPendingCount();      // warm per-process caches
        DB::enableQueryLog();
        (new ApprovalInboxService($cid))->totalPendingCount();
        $few = count(DB::getQueryLog());

        foreach (range(1, 6) as $_) {
            $mk($t);
        }
        DB::flushQueryLog();
        $this->assertSame(8, (new ApprovalInboxService($cid))->totalPendingCount());
        $many = count(DB::getQueryLog());

        $this->assertSame($few, $many);
    }

    public function test_the_inbox_detail_endpoint_returns_stats_and_timeline_to_the_approver_only(): void
    {
        $a = $this->svc->submit($this->makeRecord($this->teacher), 1, $this->teacher, null);
        $url = route('approvals.class-record-detail', $a->id);

        $this->actingAs($this->auh)->getJson($url)->assertOk()
            ->assertJsonPath('stats.enrolled', 0)
            ->assertJsonCount(4, 'timeline')
            ->assertJsonPath('timeline.1.state', 'current')
            ->assertJsonStructure(['status_label']);
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
    }
}
