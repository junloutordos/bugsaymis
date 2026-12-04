<?php

namespace Tests\Feature\ClassRecord;

use App\Mail\ClassRecord\ClassRecordQuarterDecisionMail;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalChainTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
    }

    /** teacher + AUH + ACIDAA + CID Chief and a submitted Q1. */
    private function world(): array
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);
        $a = $this->svc->submit($record, 1, $teacher, null);

        return compact('teacher', 'auh', 'acidaa', 'cid', 'record', 'a');
    }

    public function test_full_chain_approves_signs_every_stage_and_keeps_the_quarter_locked(): void
    {
        ['auh' => $auh, 'acidaa' => $acidaa, 'cid' => $cid, 'record' => $record, 'a' => $a] = $this->world();

        $this->svc->approve($a, $auh, null);
        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $acidaa, null);
        $this->assertSame(Approval::STATUS_AWAITING_CID, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $cid, null);

        $a->refresh();
        $this->assertSame(Approval::STATUS_APPROVED, $a->status);
        $this->assertSame($auh->id, (int) $a->auh_by_id);
        $this->assertSame($acidaa->id, (int) $a->acidaa_by_id);
        $this->assertSame($cid->id, (int) $a->cid_by_id);
        $this->assertTrue((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
        $stages = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $a->id)
            ->orderBy('id')->get()->pluck('metadata.stage')->all();
        $this->assertSame(['teacher_submission', 'auh_check', 'acidaa_check', 'cid_chief_check'], $stages);
    }

    public function test_pending_cid_step_shows_the_supervisory_designation_holder(): void
    {
        ['cid' => $cid, 'a' => $a] = $this->world();
        $a->forceFill(['status' => Approval::STATUS_AWAITING_CID])->save();
        $row = fn () => collect($this->svc->timelineFor($a->fresh()))->firstWhere('key', 'cid');

        $this->assertSame($cid->name, $row()['name']);
        $this->assertFalse($this->svc->isStranded($a->fresh()));

        \App\Models\FacultyLoading\LoadAssignment::whereHas('designation', fn ($q) => $q->where('code', 'CID-Chief'))->delete();

        $this->assertNull($row()['name']);
        $this->assertTrue($this->svc->isStranded($a->fresh()));
    }

    public function test_stage_skipping_and_wrong_people_are_refused(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'acidaa' => $acidaa, 'cid' => $cid, 'a' => $a] = $this->world();

        foreach ([$cid, $acidaa, $teacher, User::factory()->create()] as $nope) {
            try {
                $this->svc->approve($a->fresh(), $nope, null);
                $this->fail('only the AUH may act on awaiting_auh');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->svc->approve($a->fresh(), $auh, null);
        try {
            $this->svc->approve($a->fresh(), $auh, null);   // same person twice
            $this->fail('AUH cannot sign the ACIDAA stage');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_no_acidaa_skips_that_stage(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $a = $this->svc->submit($record, 1, $teacher, null);

        $this->svc->approve($a, $auh, null);
        $this->assertSame(Approval::STATUS_AWAITING_CID, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $cid, null);
        $this->assertSame(Approval::STATUS_APPROVED, $a->fresh()->status);
    }

    public function test_wrong_pin_leaves_state_and_signatures_untouched(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $auh->forceFill(['signature_pin' => '123456'])->save();
        $before = DigitalSignature::count();

        try {
            $this->svc->approve($a, $auh->fresh(), '999999');
            $this->fail('pin must be checked');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $this->assertSame(Approval::STATUS_AWAITING_AUH, $a->fresh()->status);
        $this->assertSame($before, DigitalSignature::count());
    }

    public function test_stale_copy_acting_twice_gets_409_and_no_second_signature(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $stale = Approval::find($a->id);

        $this->svc->approve($a, $auh, null);
        $count = DigitalSignature::count();

        try {
            $this->svc->approve($stale, $auh, null);      // stale object still says awaiting_auh
            $this->fail('expected 409');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame($count, DigitalSignature::count());
    }

    public function test_return_unlocks_the_quarter_and_resubmit_starts_cycle_two(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'record' => $record, 'a' => $a] = $this->world();

        $this->svc->returnToTeacher($a, $auh, 'Scores for Quiz 2 are missing.');

        $this->assertSame(Approval::STATUS_RETURNED, $a->fresh()->status);
        $this->assertSame('Scores for Quiz 2 are missing.', $a->fresh()->reason);
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
        $this->assertSame('draft', $record->fresh()->status);

        $b = $this->svc->submit($record->fresh(), 1, $teacher, null);
        $this->assertSame(2, $b->cycle);
    }

    public function test_return_requires_a_reason(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $this->expectException(HttpException::class);
        $this->svc->returnToTeacher($a, $auh, '   ');
    }

    public function test_teacher_can_cancel_before_anyone_signs_but_not_after(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'a' => $a] = $this->world();

        $other = $this->svc->submit($a->classRecord, 2, $teacher, null);
        $this->svc->cancel($other, $teacher);
        $this->assertSame(Approval::STATUS_CANCELLED, $other->fresh()->status);
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $a->class_record_id)->where('quarter', 2)->first()->is_locked);

        $this->svc->approve($a, $auh, null);
        try {
            $this->svc->cancel($a->fresh(), $teacher);
            $this->fail('cannot cancel after the AUH has signed');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_admin_can_act_on_any_stage_and_is_recorded_as_acting_as_admin(): void
    {
        ['a' => $a] = $this->world();
        $admin = $this->superAdmin();

        $this->svc->approve($a, $admin, null);

        $this->assertSame('admin', $a->fresh()->acting_as);
        $this->assertSame($admin->id, (int) $a->fresh()->auh_by_id);
    }

    public function test_record_status_becomes_checked_only_when_all_four_quarters_are_approved(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        foreach ([1, 2, 3, 4] as $q) {
            $a = $this->svc->submit($record->fresh(), $q, $teacher, null);
            $this->assertSame('submitted', $record->fresh()->status);
            $this->svc->approve($a, $auh, null);
            $this->svc->approve($a->fresh(), $cid, null);
            $this->assertSame($q === 4 ? 'checked' : 'draft', $record->fresh()->status);
        }
    }

    public function test_final_approval_and_return_queue_a_renderable_mail_to_the_teacher(): void
    {
        Mail::fake();
        ['teacher' => $teacher, 'auh' => $auh, 'acidaa' => $acidaa, 'cid' => $cid, 'a' => $a] = $this->world();

        $this->svc->returnToTeacher($a, $auh, 'Missing scores');
        Mail::assertQueued(ClassRecordQuarterDecisionMail::class, fn ($m) => $m->outcome === 'returned' && $m->hasTo($teacher->email));

        $b = $this->svc->submit($a->classRecord, 1, $teacher, null);
        $this->svc->approve($b, $auh, null);
        $this->svc->approve($b->fresh(), $acidaa, null);
        $this->svc->approve($b->fresh(), $cid, null);
        Mail::assertQueued(ClassRecordQuarterDecisionMail::class, fn ($m) => $m->outcome === 'approved');

        $html = (new ClassRecordQuarterDecisionMail($b->fresh(), $teacher, 'approved', $cid))->render();
        $this->assertStringContainsString('Approved and Locked', $html);
    }
}
