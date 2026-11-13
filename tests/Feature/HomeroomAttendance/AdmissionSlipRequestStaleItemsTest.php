<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** ERR-2026-0163 — a request whose dates changed after filing (resolved elsewhere, re-classified) must still be approvable. */
class AdmissionSlipRequestStaleItemsTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send')->andReturn(true));
    }

    private function svc(): AdmissionSlipRequestService
    {
        return app(AdmissionSlipRequestService::class);
    }

    private function student(): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        StudentCredential::create(['student_id' => $s->id, 'email' => "s{$s->id}@x.test", 'password' => 'secret123', 'status' => 'active', 'fcm_device_token' => 'tok']);

        return $s;
    }

    /** Resolved outside the slip service (e.g. by another process) so the request is NOT auto-closed. */
    private function coverElsewhere(AttendanceRecord $r): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => $r->student_id, 'section_id' => $this->section->id, 'infraction_date' => '2026-01-01',
            'infraction_type' => 'absence', 'excused_status' => 'excused', 'issued_by' => $this->makeRegistrar()->id, 'issued_at' => now(),
        ]);
        AttendanceRecord::whereKey($r->id)->update(['excused_status' => 'excused', 'admission_slip_id' => $slip->id]);
    }

    public function test_one_date_already_covered_does_not_block_the_others_request_69(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $c = $this->makeHomeroomRecord($s, '2026-08-13', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id, 'homeroom:'.$c->id], 'Fever', null, null);
        $this->coverElsewhere($c);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertCount(2, $approved->admission_slip_ids);
        $this->assertSame('excused', $a->fresh()->excused_status);
        $this->assertSame(['approved', 'approved', 'already_issued'], collect($approved->items)->pluck('outcome')->all());
    }

    public function test_per_date_decisions_work_when_one_date_is_already_covered(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);
        $this->coverElsewhere($b);

        // The modal sends a decision only for the open date; one for the covered date is tolerated too.
        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused', decisions: [
            ['key' => 'absence|2026-08-11', 'action' => 'approve', 'excused_status' => 'unexcused', 'unexcused_reason' => 'late_filing'],
            ['key' => 'absence|2026-08-12', 'action' => 'reject', 'note' => 'ignored — already covered'],
        ]);

        $this->assertCount(1, $approved->admission_slip_ids);
        $this->assertSame('unexcused', $a->fresh()->excused_status);
        $this->assertSame(['approved', 'already_issued'], collect($approved->items)->pluck('outcome')->all());
    }

    public function test_every_date_already_covered_closes_the_request_without_new_slips(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);
        $this->coverElsewhere($a);
        $before = AdmissionSlip::count();

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertSame($before, AdmissionSlip::count());
        $this->assertSame([], $approved->admission_slip_ids);
        $this->assertSame('already_issued', $approved->items[0]['outcome']);
        $this->assertStringContainsString('already covered', $approved->decision_note);
    }

    /** ERR-2026-0202: with every date already covered the modal sends `decisions: []`; the form refused it as "excused status is required". */
    public function test_modal_submit_with_no_open_dates_closes_the_request_over_http(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);
        $this->coverElsewhere($a);

        $this->actingAs($this->makeRegistrar())
            ->postJson(route('homeroom-attendance.admission-slip-requests.approve', $req), [
                'decisions' => [], 'attachment_type' => null, 'offense_count' => null, 'note' => null, 'sign_now' => false, 'pin' => null,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertStringContainsString('already covered', $req->fresh()->decision_note);
    }

    public function test_empty_decisions_never_approves_a_date_that_is_still_open(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);

        $this->actingAs($this->makeRegistrar())
            ->postJson(route('homeroom-attendance.admission-slip-requests.approve', $req), ['decisions' => []])
            ->assertSessionMissing('success');

        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame(0, AdmissionSlip::count());
    }

    public function test_a_request_with_no_decisions_and_no_excused_status_is_still_refused(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);

        $this->actingAs($this->makeRegistrar())
            ->postJson(route('homeroom-attendance.admission-slip-requests.approve', $req), [])
            ->assertStatus(422);

        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_a_subject_absence_that_became_a_suspected_cut_class_still_approves_request_23(): void
    {
        $s = $this->student();
        // Filed while no homeroom attendance existed for the day: a subject-level absence.
        $absent = $this->makeCutClass($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['subject_only:'.$absent->id], 'Was ill', null, null);
        $this->assertSame('subject_only', $req->items[0]['type']);
        // The adviser takes homeroom attendance later: the student was Present, so the absence is now a suspected cut.
        $this->makeHomeroomRecord($s, '2026-08-11', 'present');

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertCount(1, $approved->admission_slip_ids);
        $slip = AdmissionSlip::find($approved->admission_slip_ids[0]);
        $this->assertSame('cutting_suspected', $slip->infraction_type);
        $this->assertSame('excused', $absent->fresh()->excused_status);
    }

    public function test_a_request_that_was_already_reviewed_still_gets_a_clear_refusal(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);
        $this->svc()->reject($req, $this->makeRegistrar()->id, 'Need a certificate');

        try {
            $this->svc()->approve($req->fresh(), $this->makeRegistrar()->id, 'excused');
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('This request has already been reviewed.', $e->getMessage());
        }
    }

    public function test_the_review_runs_flag_dates_that_are_already_covered(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);
        $this->coverElsewhere($b);

        $runs = $this->svc()->reviewRuns($req, AdmissionSlip::INFRACTION_TYPE_LABELS);

        $states = collect($runs)->flatMap(fn ($r) => $r['states'])->map(fn ($st) => $st['resolved'])->all();
        $this->assertSame(['absence|2026-08-11' => false, 'absence|2026-08-12' => true], $states);
    }
}
