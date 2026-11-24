<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\DigitalSignature;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every subject teacher signs the Summary of Grading Sheet between Submit and Check. */
class ScmTeacherSigningTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private User $coordinator;

    private User $mathTeacher;

    private ClassRecord $math;

    private ClassRecord $science;

    private ScmPacket $packet;

    private int $sid;

    private array $pin = ['pin' => '123456'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->addSubjectItem('SCI 1', 'sci 1', 1.0, true, 1);
        $sid = $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($sid);
        $this->math = $this->makeScmClassRecord('Math 1', [$sid => 90]);
        $this->science = $this->makeScmClassRecord('Sci 1', [$sid => 88]);
        $this->mathTeacher = $this->math->teacher;

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        foreach ([$this->adviser, $this->coordinator, $this->mathTeacher, $this->science->teacher] as $u) {
            $this->readyToSign($u);
        }
        $this->packet = $this->makeScmPacket();
    }

    private function submit(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
    }

    private function teacherSigns(User $u)
    {
        return $this->actingAs($u)->postJson(route('scm.packets.sign', $this->packet), $this->pin);
    }

    private function signsAll(): void
    {
        $this->teacherSigns($this->mathTeacher)->assertOk();
        $this->teacherSigns($this->science->teacher)->assertOk();
    }

    public function test_submit_freezes_a_roster_of_the_subject_teachers_with_their_subjects(): void
    {
        $this->submit();

        $roster = collect(app(ScmSigningService::class)->teacherRoster($this->packet->fresh()));
        $this->assertCount(2, $roster);
        $this->assertSame(['MATH 1'], $roster->firstWhere('user_id', $this->mathTeacher->id)['subjects']);
        $this->assertSame(['SCI 1'], $roster->firstWhere('user_id', $this->science->teacher_id)['subjects']);
        $this->assertFalse($roster->contains('signed', true));
    }

    public function test_check_waits_for_every_teacher_and_then_goes_through(): void
    {
        $this->submit();
        $check = fn (array $extra = []) => $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin + $extra);

        $check()->assertStatus(422)->assertJsonCount(2, 'pending');
        $this->assertSame('submitted', $this->packet->fresh()->status);

        $this->teacherSigns($this->mathTeacher)->assertOk();
        $check()->assertStatus(422)->assertJsonCount(1, 'pending');

        $this->teacherSigns($this->science->teacher)->assertOk();
        $check()->assertOk();
        $this->assertSame('checked', $this->packet->fresh()->status);
    }

    public function test_a_teacher_signs_once_and_only_a_roster_teacher_can_sign(): void
    {
        $this->submit();
        $this->teacherSigns($this->mathTeacher)->assertOk();

        $this->teacherSigns($this->mathTeacher)->assertForbidden();                      // nothing left to sign
        $this->teacherSigns(User::factory()->create())->assertForbidden();               // not a teacher of this sheet
        $sig = DigitalSignature::where('signable_id', $this->packet->id)->where('signable_type', ScmPacket::class)
            ->where('signer_id', $this->mathTeacher->id)->get();
        $this->assertCount(1, $sig);
        $this->assertSame('teacher', $sig[0]->metadata['stage']);
        $this->assertSame(ScmSigningService::teacherKey($this->mathTeacher->id), $sig[0]->metadata['role_key']);
    }

    public function test_a_wrong_pin_does_not_sign(): void
    {
        $this->submit();
        $this->actingAs($this->mathTeacher)->postJson(route('scm.packets.sign', $this->packet), ['pin' => '000000'])->assertStatus(422);
        $this->assertCount(2, app(ScmSigningService::class)->pendingTeacherTitles($this->packet->fresh()));
    }

    public function test_check_can_go_ahead_with_a_recorded_reason(): void
    {
        $this->submit();

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin + ['override_reason' => 'Teacher is on leave'])->assertOk();

        $this->assertSame('checked', $this->packet->fresh()->status);
        $log = AuditLog::where('action', 'scm.packet.check_override')->where('auditable_id', $this->packet->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('Teacher is on leave', $log->new_values['reason']);
        $this->assertCount(2, $log->new_values['missing']);
    }

    public function test_a_column_with_no_teacher_blocks_check_until_overridden(): void
    {
        $this->submit();
        // class_records.teacher_id is NOT NULL, so an unassigned column only arises from a roster entry with no user.
        $roster = $this->packet->fresh()->teacher_roster;
        $roster[] = ['user_id' => null, 'subjects' => ['ARPAN 1']];
        ScmPacket::whereKey($this->packet->id)->update(['teacher_roster' => json_encode($roster)]);

        $unassigned = collect(app(ScmSigningService::class)->teacherRoster($this->packet->fresh()))->firstWhere('user_id', null);
        $this->assertSame('No teacher assigned', $unassigned['name']);

        $this->signsAll();
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin)->assertStatus(422)->assertJsonCount(1, 'pending');
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin + ['override_reason' => 'Class record has no teacher'])->assertOk();
    }

    public function test_a_teacher_of_several_subjects_signs_once_for_all_and_co_teachers_are_included(): void
    {
        $co = User::factory()->create();
        $this->readyToSign($co);
        ClassRecord::whereKey($this->science->id)->update(['teacher_id' => $this->mathTeacher->id]);
        ClassRecordTeacher::create(['class_record_id' => $this->science->id, 'user_id' => $co->id, 'subject_id' => $this->science->subject_id]);
        $this->submit();

        $roster = collect(app(ScmSigningService::class)->teacherRoster($this->packet->fresh()));
        $this->assertCount(2, $roster);                                                      // the Math+Science teacher, and the co-teacher
        $this->assertEqualsCanonicalizing(['MATH 1', 'SCI 1'], $roster->firstWhere('user_id', $this->mathTeacher->id)['subjects']);
        $this->assertSame(['SCI 1'], $roster->firstWhere('user_id', $co->id)['subjects']);
    }

    public function test_a_packet_submitted_before_this_existed_gets_its_roster_on_first_need_and_keeps_it(): void
    {
        ScmPacket::whereKey($this->packet->id)->update(['status' => 'submitted', 'teacher_roster' => null, 'snapshot' => json_encode(['documents' => []]), 'submitted_at' => now()]);
        $svc = app(ScmSigningService::class);

        $this->assertTrue($svc->teacherPending($this->mathTeacher, $this->packet->fresh()));
        $this->assertNotNull(ScmPacket::find($this->packet->id)->teacher_roster);

        // Teacher reassigned afterwards: the stored roster is what the round keeps asking.
        ClassRecord::whereKey($this->math->id)->update(['teacher_id' => User::factory()->create()->id]);
        $this->assertTrue($svc->teacherPending($this->mathTeacher, $this->packet->fresh()));
    }

    public function test_an_already_checked_packet_also_needs_teacher_signatures_before_lock(): void
    {
        $this->submit();
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin + ['override_reason' => 'x'])->assertOk();

        $titles = app(ScmSigningService::class)->pendingTitles($this->packet->fresh());
        $this->assertCount(2, array_filter($titles, fn ($t) => str_contains($t, 'MATH 1') || str_contains($t, 'SCI 1')));
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.lock', $this->packet), $this->pin)->assertStatus(422);

        $this->signsAll();                                                                    // teachers can still sign once it is checked
        $this->assertSame([], app(ScmSigningService::class)->pendingTeacherTitles($this->packet->fresh()));
    }

    public function test_the_backfill_command_gives_in_flight_packets_a_roster(): void
    {
        ScmPacket::whereKey($this->packet->id)->update(['status' => 'submitted', 'teacher_roster' => null, 'submitted_at' => now()]);

        $this->artisan('scm:backfill-teacher-rosters')->assertSuccessful();
        $this->assertNull(ScmPacket::find($this->packet->id)->teacher_roster);              // dry run

        $this->artisan('scm:backfill-teacher-rosters', ['--apply' => true])->assertSuccessful();
        $this->assertCount(2, ScmPacket::find($this->packet->id)->teacher_roster);
        $this->assertTrue(app(ScmSigningService::class)->isTeacherSigner($this->mathTeacher));
        $this->assertFalse(app(ScmSigningService::class)->isTeacherSigner($this->adviser));
    }

    public function test_returning_the_packet_clears_the_roster_and_starts_a_new_round(): void
    {
        $this->submit();
        $this->signsAll();

        app(\App\Services\SCM\ScmPacketService::class)->returnToDraft($this->packet->fresh(), $this->coordinator->id, 'Fix a grade');

        $fresh = $this->packet->fresh();
        $this->assertNull($fresh->teacher_roster);
        $this->assertSame(2, (int) $fresh->sign_cycle);
        $this->submit();
        $this->assertFalse(collect(app(ScmSigningService::class)->teacherRoster($this->packet->fresh()))->contains('signed', true));
    }

    public function test_the_teacher_sees_the_item_in_the_inbox_and_signs_it_there(): void
    {
        $this->submit();

        $this->actingAs($this->mathTeacher)->get(route('approvals.inbox'))
            ->assertInertia(fn ($page) => $page->has('tabs', fn ($tabs) => $tabs->where('0.type', 'scm_packet_signatures')->where('0.count', 1)->etc()));
        $this->actingAs($this->mathTeacher)->post(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), $this->pin)->assertRedirect();

        $this->assertFalse(app(ScmSigningService::class)->teacherPending($this->mathTeacher, $this->packet->fresh()));
        $this->actingAs(User::factory()->create())->post(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), $this->pin)->assertForbidden();
    }

    public function test_a_teacher_can_read_only_the_grading_sheet_pdf(): void
    {
        $this->submit();

        $this->actingAs($this->mathTeacher)->get(route('scm.packets.pdf', [$this->packet, 'grading_sheet']))->assertOk();
        $this->actingAs($this->mathTeacher)->get(route('scm.packets.pdf', [$this->packet, 'class_profile']))->assertForbidden();
        $this->actingAs($this->mathTeacher)->get(route('scm.packets.pdf', $this->packet))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('scm.packets.pdf', [$this->packet, 'grading_sheet']))->assertForbidden();
    }

    public function test_the_grading_sheet_prints_a_subject_teachers_block(): void
    {
        $this->submit();
        $this->teacherSigns($this->mathTeacher)->assertOk();
        $svc = app(ScmSigningService::class);
        $packet = $this->packet->fresh();

        $html = $this->renderSignatureHtml(app(ScmPdfService::class), $packet->snapshot, $svc->printData($packet), $svc->teacherRoster($packet));

        $this->assertStringContainsString('Subject teachers', $html);
        $this->assertStringContainsString('MATH 1', $html);
        $this->assertStringContainsString('SCI 1', $html);
        $this->assertStringContainsString('Digitally signed', $html);                       // the Math teacher's stamp
    }

    /**
     * ERR-2026-0215: a Grade 7-Opal student kept an inactive Q1 row in a Turquoise Earth Science record. That one row
     * pulled the whole Turquoise record in, so every Turquoise student's entry put the Turquoise teacher on Opal's roster.
     */
    public function test_roster_ignores_a_record_pulled_in_only_by_one_students_inactive_enrollment(): void
    {
        $sid = $this->sid;
        $other = $this->makeScmSection(7);
        $b1 = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $b2 = $this->makeScmStudent('CHARLIE', 'Cy', 'F');
        $this->enrollScm($b1, $other);
        $this->enrollScm($b2, $other);
        // The other section's own Sci 1 record, holding our student's stale (inactive, ungraded) row.
        $stray = $this->makeScmClassRecord('Sci 1', [$b1 => 80, $b2 => 85, $sid => null]);
        $stray->update(['section_id' => $other->id]);
        ClassRecordStudent::where('student_id', $sid)->whereHas('quarter', fn ($q) => $q->where('class_record_id', $stray->id))
            ->update(['is_active' => false]);

        $ids = collect(app(ScmDataCollector::class)->gradeTeachers($this->packet))->pluck('user_id')->all();

        $this->assertEqualsCanonicalizing([$this->mathTeacher->id, $this->science->teacher_id], $ids);
        $this->assertNotContains($stray->teacher_id, $ids);
    }

    /** Guard: a pooled record in another section that really supplies this section's student keeps its teacher on the roster. */
    public function test_roster_keeps_the_teacher_of_a_pooled_record_that_grades_a_section_student(): void
    {
        $sid = $this->sid;
        $other = $this->makeScmSection(7);
        $b1 = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($b1, $other);
        $this->addSubjectItem('ELEC 1', 'elec 1', 1.0, true, 2);
        $pooled = $this->makeScmClassRecord('Elec 1', [$sid => 91, $b1 => 84]);
        $pooled->update(['section_id' => $other->id]);

        $roster = collect(app(ScmDataCollector::class)->gradeTeachers($this->packet));

        $this->assertSame(['ELEC 1'], $roster->firstWhere('user_id', $pooled->teacher_id)['subjects']);
        $this->assertCount(3, $roster);
    }

    private function renderSignatureHtml(ScmPdfService $pdf, array $vm, array $signed, array $teachers): string
    {
        $m = new \ReflectionMethod($pdf, 'signatureBlocks');
        $m->setAccessible(true);
        $blocks = $m->invoke($pdf, $vm, 'grading_sheet', $signed, $teachers);

        return view('scm._signatures', ['blocks' => $blocks, 'sigFooter' => null])->render();
    }
}
