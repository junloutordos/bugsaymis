<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestReviewTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
        $this->pushes = [];
        $this->mock(FcmService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function ($token, $title, $body, $data = []) {
                $this->pushes[] = compact('title', 'body', 'data');

                return true;
            });
        });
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

    public function test_approve_issues_one_slip_per_incident_and_links_rows(): void
    {
        $s = $this->student();
        $r1 = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $r2 = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$r1->id, 'homeroom:'.$r2->id], 'Fever', 'medical_certificate', null);
        $registrar = $this->makeRegistrar();

        $approved = $this->svc()->approve($req, $registrar->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertCount(2, $approved->admission_slip_ids);
        $this->assertSame(2, AdmissionSlip::where('student_id', $s->id)->where('excused_status', 'excused')->count());
        $this->assertSame('excused', $r1->fresh()->excused_status);
        $this->assertSame('excused', $r2->fresh()->excused_status);
        $this->assertSame($registrar->id, $approved->reviewed_by);
        $this->assertSame('Fever', AdmissionSlip::find($approved->admission_slip_ids[0])->reason);
        $this->assertSame('admission_slip_decision', $this->pushes[0]['data']['type']);
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }

    public function test_cut_class_in_a_synthetic_section_is_approvable_with_default_count(): void
    {
        $s = $this->student();
        $sci = $this->makeSection('SCI-'.uniqid());
        $c1 = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);
        $c2 = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);
        // Same student + date = one incident: a single merged item (keyed by its lowest record id) covering both subjects.
        $req = $this->svc()->submit($s->id, ['subject_cutting:'.min($c1->id, $c2->id)], 'Overslept', null, null);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'unexcused');

        $this->assertCount(1, $approved->admission_slip_ids);
        $slip = AdmissionSlip::find($approved->admission_slip_ids[0]);
        $this->assertSame(2, $slip->offense_count);
        $this->assertSame($this->section->id, $slip->section_id);
        $this->assertSame('unexcused', $c1->fresh()->excused_status);
        $this->assertSame('unexcused', $c2->fresh()->excused_status);
    }

    public function test_explicit_offense_count_only_for_single_incident(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'tardy');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');
        $multi = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Traffic', null, null);

        try {
            $this->svc()->approve($multi, $this->makeRegistrar()->id, 'excused', 15);
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('pending', $multi->fresh()->status);

        $this->svc()->cancel($multi, $s->id);
        $single = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Traffic', null, null);
        $approved = $this->svc()->approve($single, $this->makeRegistrar()->id, 'excused', 15);
        $this->assertSame(15, AdmissionSlip::find($approved->admission_slip_ids[0])->offense_count);
    }

    public function test_item_resolved_meanwhile_is_skipped_and_the_rest_still_approved(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);
        $registrar = $this->makeRegistrar();

        // Registrar resolves item B directly in the meantime.
        app(AdmissionSlipService::class)->issue([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);
        $before = AdmissionSlip::count();

        $approved = $this->svc()->approve($req, $registrar->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertSame($before + 1, AdmissionSlip::count());          // only item A got a new slip
        $this->assertCount(1, $approved->admission_slip_ids);
        $this->assertSame('excused', AttendanceRecord::find($a->id)->excused_status);
        $this->assertSame('unexcused', AttendanceRecord::find($b->id)->excused_status);   // B untouched by this approval
        $this->assertSame(['approved', 'already_issued'], collect($approved->items)->pluck('outcome')->all());
    }

    public function test_cannot_review_twice(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);
        $this->svc()->reject($req, $this->makeRegistrar()->id, 'Need a medical certificate');

        $this->expectException(HttpException::class);
        $this->svc()->approve($req->fresh(), $this->makeRegistrar()->id, 'excused');
    }

    public function test_reject_requires_note_pushes_student_and_returns_items_to_needs_slip(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);

        try {
            $this->svc()->reject($req, $this->makeRegistrar()->id, '  ');
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('Remarks are required', $e->getMessage());
        }

        $rejected = $this->svc()->reject($req, $this->makeRegistrar()->id, 'Attach a medical certificate');

        $this->assertSame('rejected', $rejected->status);
        $this->assertSame('Attach a medical certificate', $rejected->decision_note);
        $this->assertSame('Class Admission Slip request returned', $this->pushes[0]['title']);
        $this->assertStringContainsString('Attach a medical certificate', $this->pushes[0]['body']);
        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);
        $this->assertNull($items[0]['request_status']);
    }
}
