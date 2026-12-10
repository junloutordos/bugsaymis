<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordIlaRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\IlaMonitoringReport;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\ClassRecord\IlaMonitoringReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/** ILA Monitoring Report (SWR-2026-0073): Subject Teacher → Homeroom Coordinator → ACIDAA → CID Chief. */
class IlaMonitoringReportTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use \Tests\Feature\Delegation\Concerns\DelegationFixtures;
    use RefreshDatabase;

    private Section $section;
    private User $teacher;
    private User $coordinator;
    private User $acidaa;
    private User $cid;
    private ClassRecord $record;
    private ClassRecordQuarter $quarter;
    private ClassRecordStudent $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();

        $this->section = $this->makeSection();
        $this->teacher = User::factory()->create();
        $this->record = $this->makeRecord($this->teacher, $this->section);
        $this->record->subject->update(['has_ilp' => true]);
        $this->quarter = $this->makeQuarter($this->record, 1);
        $this->coordinator = $this->makeCoordinator($this->section);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();

        $this->ana = $this->student('ABASOLO', 'Ana', 1);
        $this->student('BABATOGON', 'Ben', 2);
        foreach (['2025-09-01', '2025-09-02', '2025-09-03'] as $i => $date) {
            ClassRecordIlaDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => $date, 'sort_order' => $i + 1, 'is_auto_generated' => true]);
        }
        ClassRecordIlaRecord::create([
            'class_record_ila_date_id' => ClassRecordIlaDate::first()->id,
            'class_record_student_id' => $this->ana->id, 'status' => 'non_compliant',
        ]);
    }

    private function student(string $family, string $given, int $seq): ClassRecordStudent
    {
        return ClassRecordStudent::create([
            'class_record_quarter_id' => $this->quarter->id, 'student_id' => 2000 + $seq,
            'family_name' => $family, 'given_name' => $given, 'sex' => 'M',
            'sequence_number' => $seq, 'is_active' => true,
        ]);
    }

    private function svc(): IlaMonitoringReportService
    {
        return app(IlaMonitoringReportService::class);
    }

    private function submit(User $user, ?ClassRecord $record = null, array $body = [])
    {
        return $this->actingAs($user)->postJson(route('class-records.ila.report.submit', ['classRecord' => ($record ?? $this->record)->id, 'q' => 1]), $body);
    }

    private function report(?ClassRecord $record = null): IlaMonitoringReport
    {
        return IlaMonitoringReport::where('class_record_id', ($record ?? $this->record)->id)->where('quarter', 1)->firstOrFail();
    }

    private function inbox(User $user, string $action, array $body = [], ?IlaMonitoringReport $report = null)
    {
        return $this->actingAs($user)->post('/inbox/ila_monitoring_reports/'.($report ?? $this->report())->id.'/'.$action, $body);
    }

    private function advanceTo(string $status): void
    {
        $this->submit($this->teacher)->assertOk();
        if ($status === IlaMonitoringReport::STATUS_AWAITING_COORDINATOR) {
            return;
        }
        $this->inbox($this->coordinator, 'approve')->assertRedirect();
        if ($status === IlaMonitoringReport::STATUS_AWAITING_ACIDAA) {
            return;
        }
        $this->inbox($this->acidaa, 'approve')->assertRedirect();
    }

    // ── Submission ──────────────────────────────────────────────────────────

    public function test_the_teacher_submits_and_signs_and_the_report_is_frozen(): void
    {
        $this->submit($this->teacher)->assertOk()->assertJsonPath('workflow.status', IlaMonitoringReport::STATUS_AWAITING_COORDINATOR);

        $r = $this->report();
        $this->assertSame($this->teacher->id, $r->prepared_by_id);
        $this->assertSame($this->coordinator->id, $r->coordinator_user_id);
        $this->assertSame($this->acidaa->id, $r->acidaa_user_id);
        $this->assertCount(3, $r->snapshot['dates']);
        $this->assertCount(2, $r->snapshot['students']);
        $this->assertSame(['compliant' => 2, 'non_compliant' => 1], $r->snapshot['totals'][$this->ana->id]);
        $this->assertDatabaseCount('digital_signatures', 1);
    }

    public function test_only_the_subject_teacher_can_submit(): void
    {
        $this->submit($this->cid)->assertForbidden();           // holds class-records.admin-like authority, still not the teacher
        $this->submit($this->coordinator)->assertForbidden();
        $this->submit(User::factory()->create())->assertForbidden();
        $this->assertDatabaseCount('ila_monitoring_reports', 0);
    }

    public function test_a_subject_without_an_ilp_cannot_be_submitted(): void
    {
        $this->record->subject->update(['has_ilp' => false]);

        $this->submit($this->teacher)->assertForbidden();
    }

    public function test_a_quarter_without_ila_dates_cannot_be_submitted(): void
    {
        ClassRecordIlaDate::where('class_record_quarter_id', $this->quarter->id)->delete();

        $this->submit($this->teacher)->assertStatus(422);
        $this->assertDatabaseCount('ila_monitoring_reports', 0);
    }

    public function test_a_report_cannot_be_submitted_twice(): void
    {
        $this->submit($this->teacher)->assertOk();

        $this->submit($this->teacher)->assertStatus(409);
        $this->assertDatabaseCount('digital_signatures', 1);
    }

    public function test_a_wrong_pin_changes_nothing(): void
    {
        $this->teacher->forceFill(['signature_pin' => Hash::make('123456')])->save();

        $this->submit($this->teacher, null, ['pin' => '000000'])->assertStatus(422);

        $this->assertDatabaseCount('ila_monitoring_reports', 0);
        $this->assertDatabaseCount('digital_signatures', 0);
        $this->submit($this->teacher, null, ['pin' => '123456'])->assertOk();
    }

    // ── The chain ───────────────────────────────────────────────────────────

    public function test_full_chain_coordinator_then_acidaa_then_cid_chief(): void
    {
        $this->submit($this->teacher)->assertOk();

        // nobody can jump the queue
        $this->inbox($this->acidaa, 'approve')->assertForbidden();
        $this->inbox($this->cid, 'approve')->assertForbidden();
        $this->inbox($this->teacher, 'approve')->assertForbidden();

        $this->inbox($this->coordinator, 'approve')->assertRedirect();
        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_ACIDAA, $this->report()->status);

        $this->inbox($this->coordinator, 'approve')->assertStatus(403);   // already signed their stage
        $this->inbox($this->cid, 'approve')->assertForbidden();
        $this->inbox($this->acidaa, 'approve')->assertRedirect();
        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_CID, $this->report()->status);

        $this->inbox($this->cid, 'approve')->assertRedirect();
        $r = $this->report();
        $this->assertSame(IlaMonitoringReport::STATUS_APPROVED, $r->status);
        $this->assertSame([$this->teacher->id, $this->coordinator->id, $this->acidaa->id, $this->cid->id],
            [$r->prepared_by_id, $r->coordinator_by_id, $r->acidaa_by_id, $r->cid_by_id]);
        $this->assertDatabaseCount('digital_signatures', 4);
    }

    private function cover(User $delegator, User $delegate): void
    {
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['ila_monitoring_reports']]);
        $r = $this->acceptedRequest($delegator, $delegate, ['starts' => now()->toDateString()]);
        app(\App\Services\Delegation\DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_delegates_sign_the_acidaa_and_cid_stages_as_themselves_but_never_the_coordinator_stage(): void
    {
        $acidaaDelegate = $this->emp();
        $cidDelegate = $this->emp();
        $this->cover($this->acidaa, $acidaaDelegate);
        $this->cover($this->cid, $cidDelegate);
        $this->submit($this->teacher)->assertOk();

        // Nothing here is delegable until the coordinator, who is not an approver, has signed.
        $this->inbox($acidaaDelegate, 'approve')->assertForbidden();
        $this->inbox($cidDelegate, 'approve')->assertForbidden();
        $this->inbox($this->coordinator, 'approve')->assertRedirect();

        $this->inbox($cidDelegate, 'approve')->assertForbidden();
        $this->inbox($acidaaDelegate, 'approve');
        $this->assertSame($acidaaDelegate->id, (int) $this->report()->acidaa_by_id);

        $this->inbox($acidaaDelegate, 'approve')->assertForbidden();
        $this->inbox($cidDelegate, 'approve');
        $this->assertSame(IlaMonitoringReport::STATUS_APPROVED, $this->report()->status);
        $this->assertSame($cidDelegate->id, (int) $this->report()->cid_by_id);
        $this->assertSame(2, \App\Models\DelegationAction::count());
    }

    public function test_a_stale_second_click_gets_409_and_no_second_signature(): void
    {
        $this->submit($this->teacher)->assertOk();
        $stale = $this->report();

        $this->svc()->approve($this->report(), $this->coordinator, null);

        try {
            $this->svc()->approve($stale, $this->coordinator, null);
            $this->fail('A stale approval must not succeed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseCount('digital_signatures', 2);
    }

    public function test_a_wrong_pin_leaves_the_stage_unsigned(): void
    {
        $this->submit($this->teacher)->assertOk();
        $this->coordinator->forceFill(['signature_pin' => Hash::make('123456')])->save();

        $this->inbox($this->coordinator, 'approve', ['pin' => '000000'])->assertSessionHasErrors('pin');

        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_COORDINATOR, $this->report()->status);
        $this->assertDatabaseCount('digital_signatures', 1);
    }

    public function test_one_pin_signs_several_reports_in_bulk(): void
    {
        $other = $this->makeRecord($this->teacher, $this->section, $this->makeSubject());
        $other->subject->update(['has_ilp' => true]);
        $q = $this->makeQuarter($other, 1);
        ClassRecordIlaDate::create(['class_record_quarter_id' => $q->id, 'date' => '2025-09-01', 'sort_order' => 1, 'is_auto_generated' => true]);

        $this->submit($this->teacher)->assertOk();
        $this->submit($this->teacher, $other)->assertOk();
        $ids = IlaMonitoringReport::pluck('id')->all();

        $this->actingAs($this->coordinator)->postJson('/inbox/bulk-approve', ['type' => 'ila_monitoring_reports', 'ids' => $ids])->assertOk();

        $this->assertSame(2, IlaMonitoringReport::where('status', IlaMonitoringReport::STATUS_AWAITING_ACIDAA)->count());
    }

    // ── Returning ───────────────────────────────────────────────────────────

    public function test_any_signer_can_return_it_with_a_reason_and_the_teacher_resubmits(): void
    {
        $this->advanceTo(IlaMonitoringReport::STATUS_AWAITING_ACIDAA);

        $this->inbox($this->acidaa, 'decline', [])->assertSessionHasErrors();         // a reason is required
        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_ACIDAA, $this->report()->status);

        $this->inbox($this->acidaa, 'decline', ['reason' => 'Ana was absent on Sept 1'])->assertRedirect();

        $r = $this->report();
        $this->assertSame(IlaMonitoringReport::STATUS_DRAFT, $r->status);
        $this->assertSame(2, $r->cycle);
        $this->assertNull($r->snapshot);
        $this->assertNull($r->coordinator_by_id);
        $this->assertSame('Ana was absent on Sept 1', $r->returned_reason);

        $this->submit($this->teacher)->assertOk();
        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_COORDINATOR, $this->report()->status);
        $this->assertSame(2, $this->report()->cycle);
    }

    public function test_someone_outside_the_chain_cannot_return_it(): void
    {
        $this->submit($this->teacher)->assertOk();

        $this->inbox($this->acidaa, 'decline', ['reason' => 'not yet your turn'])->assertForbidden();
        $this->inbox($this->teacher, 'decline', ['reason' => 'x'])->assertForbidden();
        $this->assertSame(IlaMonitoringReport::STATUS_AWAITING_COORDINATOR, $this->report()->status);
    }

    // ── The edit lock ───────────────────────────────────────────────────────

    private function mark(User $user, string $status = 'non_compliant')
    {
        return $this->actingAs($user)->postJson(route('class-records.ila.upsert', ['classRecord' => $this->record->id, 'q' => 1]), [
            'records' => [['date_id' => ClassRecordIlaDate::first()->id, 'student_id' => $this->ana->id, 'status' => $status]],
        ]);
    }

    public function test_the_ila_is_locked_while_the_report_is_with_the_signers(): void
    {
        $this->submit($this->teacher)->assertOk();

        $this->mark($this->teacher, 'compliant')->assertForbidden();
        $this->actingAs($this->teacher)->postJson(route('class-records.ila.store-date', ['classRecord' => $this->record->id, 'q' => 1]), ['date' => '2025-09-10'])->assertForbidden();
        $this->assertSame('non_compliant', ClassRecordIlaRecord::where('class_record_student_id', $this->ana->id)->first()->status);

        $this->inbox($this->coordinator, 'decline', ['reason' => 'fix it'])->assertRedirect();
        $this->mark($this->teacher, 'compliant')->assertOk();   // returned: editable again
    }

    public function test_viewing_the_grid_does_not_add_default_marks_to_a_locked_quarter(): void
    {
        $this->submit($this->teacher)->assertOk();
        $before = ClassRecordIlaRecord::count();

        $this->actingAs($this->teacher)->getJson(route('class-records.ila.index', ['classRecord' => $this->record->id, 'q' => 1]))
            ->assertOk()->assertJsonPath('workflow.locked', true);

        $this->assertSame($before, ClassRecordIlaRecord::count());
    }

    // ── What the signers sign ───────────────────────────────────────────────

    public function test_the_signed_numbers_cannot_drift_from_later_edits(): void
    {
        $this->submit($this->teacher)->assertOk();
        ClassRecordIlaRecord::where('class_record_student_id', $this->ana->id)->delete();

        $frozen = $this->svc()->printDataFromSnapshot($this->report()->snapshot);

        $this->assertSame('non_compliant', $frozen['recordsMap']->get($this->ana->id.'_'.ClassRecordIlaDate::first()->id));
        $this->assertSame(1, $frozen['totals']->get($this->ana->id)['non_compliant']);
        $this->assertCount(3, $frozen['dates']);
    }

    public function test_the_pdf_renders_before_and_after_submission_for_the_teacher(): void
    {
        $url = route('class-records.ila.pdf', ['classRecord' => $this->record->id, 'q' => 1]);
        $res = $this->actingAs($this->teacher)->get($url);
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));

        $this->advanceTo(IlaMonitoringReport::STATUS_AWAITING_CID);
        $this->inbox($this->cid, 'approve')->assertRedirect();

        $res = $this->actingAs($this->coordinator)->get($url);
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertSame(4, count($this->svc()->signaturesFor($this->report())));
    }

    // ── The Approvals Inbox ─────────────────────────────────────────────────

    public function test_each_signer_sees_the_report_in_the_inbox_only_at_their_stage(): void
    {
        $tab = fn (User $u) => collect((new ApprovalInboxService($u))->getPendingItems())->firstWhere('type', 'ila_monitoring_reports');

        $this->submit($this->teacher)->assertOk();
        $this->assertNotNull($tab($this->coordinator));
        $this->assertNull($tab($this->acidaa));
        $this->assertNull($tab($this->cid));
        $this->assertNull($tab($this->teacher));

        $this->inbox($this->coordinator, 'approve');
        $this->assertNull($tab($this->coordinator));
        $this->assertNotNull($tab($this->acidaa));
        $this->assertNull($tab($this->cid));

        $this->inbox($this->acidaa, 'approve');
        $this->assertNotNull($tab($this->cid));
    }

    public function test_a_homeroom_coordinator_with_no_other_approver_role_can_open_the_inbox(): void
    {
        $this->actingAs($this->coordinator)->get(route('approvals.inbox'))->assertForbidden();   // nothing waiting: not an approver

        $this->submit($this->teacher)->assertOk();

        $this->actingAs($this->coordinator)->get(route('approvals.inbox'))->assertOk();
    }
    // ── Signing dates (SWR-2026-0076) ───────────────────────────────────────

    public function test_each_signed_stage_carries_its_signing_date_and_unsigned_stages_do_not(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 09:00', 'Asia/Manila'));
        $this->submit($this->teacher)->assertOk();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-10 23:30', 'Asia/Manila'));
        $this->inbox($this->coordinator, 'approve')->assertRedirect();

        $sigs = $this->svc()->signaturesFor($this->report());

        $this->assertSame('Dec 8, 2026', $sigs['prepared']['signed_on']);
        $this->assertSame('Dec 10, 2026', $sigs['coordinator']['signed_on']);
        $this->assertArrayNotHasKey('acidaa', $sigs);
        $this->assertArrayNotHasKey('cid', $sigs);
    }

    public function test_the_printed_report_shows_the_date_signed_under_each_signature(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 09:00', 'Asia/Manila'));
        $this->submit($this->teacher)->assertOk();
        $this->inbox($this->coordinator, 'approve')->assertRedirect();
        $sigs = $this->svc()->signaturesFor($this->report());

        $html = view('class-record.partials.ila-pdf-signatories', [
            'signatures' => $sigs, 'preparedName' => 'T', 'coordinatorName' => 'C', 'acidaaName' => 'A', 'cidChiefName' => 'H',
        ])->render();

        $this->assertSame(2, substr_count($html, 'Signed: Dec 8, 2026'));
    }

    // ── Approval emails (SWR-2026-0076) ─────────────────────────────────────

    private function administrator(): User
    {
        $u = User::factory()->create(['email' => 'admin@example.test']);
        $u->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator']));

        return $u;
    }

    public function test_an_administrator_is_not_emailed_about_a_submitted_ila_report_but_its_signer_is(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->coordinator->update(['email' => 'coord@example.test']);
        $admin = $this->administrator();
        $emails = app(\App\Services\Approvals\ApproverEmailService::class);
        $emails->run(); // baseline

        $this->submit($this->teacher)->assertOk();
        $emails->run();

        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\ApprovalActionNeededMail::class, fn ($m) => $m->hasTo('coord@example.test'));
        \Illuminate\Support\Facades\Mail::assertNotQueued(\App\Mail\ApprovalActionNeededMail::class, fn ($m) => $m->hasTo($admin->email));
    }

    public function test_an_administrator_who_is_the_designated_signer_is_still_emailed(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $admin = $this->administrator();
        $this->coordinator->update(['email' => 'coord@example.test']);
        $emails = app(\App\Services\Approvals\ApproverEmailService::class);
        $emails->run();

        $this->submit($this->teacher)->assertOk();
        $this->report()->update(['coordinator_user_id' => $admin->id]); // the Administrator holds this stage by designation
        $emails->run();

        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\ApprovalActionNeededMail::class, fn ($m) => $m->hasTo($admin->email));
    }
}
