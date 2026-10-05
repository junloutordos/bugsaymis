<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** Fix pass from the whole-branch review: closed-loop requests, concurrency, error UX, notify-after-commit. */
class AdmissionSlipRequestHardeningTest extends TestCase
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

    private function absence(string $date = '2026-08-12'): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);

        return [$s, $this->makeHomeroomRecord($s, $date, 'absent')];
    }

    private function issueDirectly($student, string $date, int $registrarId): AdmissionSlip
    {
        return app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id, 'infraction_date' => $date,
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
        ], $registrarId, $this->term->id);
    }

    public function test_issuing_a_slip_directly_closes_the_students_covering_request(): void
    {
        [$s, $rec] = $this->absence();
        $req = $this->svc()->submit($s->id, ['homeroom:'.$rec->id], 'Fever', null, null);
        $registrar = $this->makeRegistrar();

        $slip = $this->issueDirectly($s, '2026-08-12', $registrar->id);

        $req = $req->fresh();
        $this->assertSame('approved', $req->status);
        $this->assertSame([$slip->id], $req->admission_slip_ids);
        $this->assertSame($registrar->id, $req->reviewed_by);
    }

    public function test_a_request_with_items_still_unresolved_stays_pending_after_a_partial_direct_issue(): void
    {
        [$s, $a] = $this->absence('2026-08-11');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);

        $this->issueDirectly($s, '2026-08-11', $this->makeRegistrar()->id);

        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_approving_a_stale_copy_of_an_already_rejected_request_fails(): void
    {
        [$s, $rec] = $this->absence();
        $req = $this->svc()->submit($s->id, ['homeroom:'.$rec->id], 'Fever', null, null);
        $stale = AdmissionSlipRequest::find($req->id);
        $this->svc()->reject($req, $this->makeRegistrar()->id, 'Need a certificate');

        try {
            $this->svc()->approve($stale, $this->makeRegistrar()->id, 'excused');
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertSame(0, AdmissionSlip::count());
    }

    public function test_cancelling_a_stale_copy_of_an_already_approved_request_fails(): void
    {
        [$s, $rec] = $this->absence();
        $req = $this->svc()->submit($s->id, ['homeroom:'.$rec->id], 'Fever', null, null);
        $stale = AdmissionSlipRequest::find($req->id);
        $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused');

        try {
            $this->svc()->cancel($stale, $s->id);
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame('approved', $req->fresh()->status);
    }

    public function test_issue_can_defer_notifications_until_the_caller_commits(): void
    {
        [$s] = $this->absence();
        $adviser = \App\Models\User::factory()->create();
        $this->assignAdviserTo($adviser);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused',
        ], $this->makeRegistrar()->id, $this->term->id, notify: false);

        $this->assertSame(0, DatabaseNotification::where('notifiable_id', $adviser->id)->count());

        app(AdmissionSlipService::class)->notifyRecipients($slip);

        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $adviser->id)->count());
    }

    public function test_approve_notifies_the_adviser_once_per_issued_slip(): void
    {
        [$s, $a] = $this->absence('2026-08-11');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $adviser = \App\Models\User::factory()->create();
        $this->assignAdviserTo($adviser);
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);

        $this->svc()->approve($req, $this->makeRegistrar()->id, 'excused');

        $this->assertSame(2, DatabaseNotification::where('notifiable_id', $adviser->id)
            ->where('data->request_type', 'Class Admission Slip')->count());
    }

    public function test_registrar_sees_a_flash_error_not_a_raw_422_when_items_were_resolved(): void
    {
        [$s, $a] = $this->absence('2026-08-11');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);
        $registrar = $this->makeRegistrar();
        // Resolve only one of the two items out-of-band without closing the request (items differ → request stays pending).
        $this->issueDirectly($s, '2026-08-12', $registrar->id);

        $this->actingAs($registrar)
            ->from('/homeroom-attendance/admission-slips')
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused'])
            ->assertRedirect('/homeroom-attendance/admission-slips')
            ->assertSessionHas('error');
    }

    private function assignAdviserTo(\App\Models\User $user): void
    {
        $category = \App\Models\FacultyLoading\DesignationCategory::firstOrCreate(['code' => 'HR_ADV'], ['name' => 'HR_ADV', 'is_active' => true]);
        $designation = \App\Models\FacultyLoading\Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $this->section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = \App\Models\FacultyLoading\FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $this->section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }
}
