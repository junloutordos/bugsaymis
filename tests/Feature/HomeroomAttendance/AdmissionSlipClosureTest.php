<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Jobs\HomeroomAttendance\CloseAdmissionSlipItems;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipClosure;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\FlagAttendanceDate;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\QuarterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/** Closing a pending Class Admission Slip item WITHOUT issuing a slip (e.g. Q1 slips issued manually on paper). */
class AdmissionSlipClosureTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        $this->registrar = $this->makeRegistrar();
    }

    private function student(): Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);

        return $s;
    }

    private function closeData(Student $s, string $date, string $type, array $extra = []): array
    {
        return $extra + [
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => $date,
            'infraction_type' => $type, 'excused_status' => 'excused', 'reason_code' => 'manual_issued',
        ];
    }

    private function service(): AdmissionSlipService
    {
        return app(AdmissionSlipService::class);
    }

    private function calendar(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2026-08-01', 'end_date' => '2026-09-30']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => null]);
    }

    // ── service ────────────────────────────────────────────────────────────────

    public function test_closing_a_whole_day_absence_resolves_every_row_without_a_slip(): void
    {
        $s = $this->student();
        $home = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $subject = $this->makeCutClass($s, '2026-08-12', 'absent');

        $closure = $this->service()->close($this->closeData($s, '2026-08-12', 'absence', ['excused_status' => 'unexcused']), $this->registrar->id);

        $this->assertSame(0, AdmissionSlip::count());
        $this->assertSame('unexcused', $home->fresh()->excused_status);
        $this->assertSame($closure->id, (int) $home->fresh()->admission_slip_closure_id);
        $this->assertNull($home->fresh()->admission_slip_id);
        $this->assertSame('unexcused', $subject->fresh()->excused_status);
        $this->assertSame($closure->id, (int) $subject->fresh()->admission_slip_closure_id);
        $this->assertCount(0, $this->service()->pending($this->section->id));
        $this->assertSame($this->section->school_year_id, $closure->school_year_id);
    }

    public function test_closing_covers_the_same_days_flag_absence_like_a_slip_does(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $day = FlagAttendanceDate::create(['section_id' => $this->section->id, 'event_type' => 'flag_ceremony', 'date' => '2026-08-12', 'school_year_id' => $this->sy->id, 'taken_by' => $this->registrar->id]);
        $flag = FlagAttendanceRecord::create(['homeroom_flag_attendance_date_id' => $day->id, 'student_id' => $s->id, 'status' => 'absent']);

        $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);

        $this->assertSame('excused', $flag->fresh()->excused_status);
        $this->assertNotNull($flag->fresh()->admission_slip_closure_id);
        $this->assertCount(0, $this->service()->pending($this->section->id));
    }

    public function test_closing_a_teacher_marked_cut_class_in_a_synthetic_section(): void
    {
        $s = $this->student();
        $sci = $this->makeSection('SCI-'.uniqid());
        $car = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);

        $this->assertCount(1, $this->service()->pending($this->section->id));

        $this->service()->close($this->closeData($s, '2026-08-13', 'cut_class'), $this->registrar->id);

        $this->assertSame('excused', $car->fresh()->excused_status);
        $this->assertCount(0, $this->service()->pending($this->section->id));
    }

    public function test_an_item_that_is_no_longer_pending_cannot_be_closed_twice(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);

        try {
            $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);
            $this->fail('Expected a 422.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        // The failed attempt rolls back: still exactly one closure.
        $this->assertSame(1, AdmissionSlipClosure::count());
    }

    public function test_a_slip_issued_for_an_item_cannot_be_closed_over(): void
    {
        $s = $this->student();
        $home = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $this->service()->issue($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id, $this->term->id);

        $this->expectException(HttpException::class);
        $this->service()->close($this->closeData($s, '2026-08-12', 'absence', ['excused_status' => 'unexcused']), $this->registrar->id);
    }

    public function test_close_many_skips_resolved_items_and_keeps_the_rest(): void
    {
        $a = $this->student();
        $b = $this->student();
        $this->makeHomeroomRecord($a, '2026-08-12', 'absent');
        $this->makeHomeroomRecord($b, '2026-08-12', 'tardy');
        $this->service()->close($this->closeData($a, '2026-08-12', 'absence'), $this->registrar->id);

        $result = $this->service()->closeMany([
            $this->closeData($a, '2026-08-12', 'absence'),
            $this->closeData($b, '2026-08-12', 'tardy', ['excused_status' => 'unexcused']),
        ], ['excused_status' => 'excused', 'reason_code' => 'manual_issued'], $this->registrar->id, 'batch-1');

        $this->assertSame(['closed' => 1, 'skipped' => 1], $result);
        $this->assertSame('unexcused', AttendanceRecord::where('student_id', $b->id)->value('excused_status'));
        $this->assertSame('batch-1', AdmissionSlipClosure::latest('id')->value('batch'));
    }

    public function test_reopen_puts_the_item_back_in_the_queue_and_can_then_be_issued(): void
    {
        $s = $this->student();
        $home = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $closure = $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);

        $this->service()->reopen($closure, $this->registrar->id);

        $this->assertSame('n_a', $home->fresh()->excused_status);
        $this->assertNull($home->fresh()->admission_slip_closure_id);
        $this->assertNotNull($closure->fresh()->reopened_at);
        $this->assertSame($this->registrar->id, $closure->fresh()->reopened_by);
        $this->assertCount(1, $this->service()->pending($this->section->id));
        $this->assertSame(0, AdmissionSlipClosure::active()->count());

        $this->service()->issue($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id, $this->term->id);
        $this->assertSame(1, AdmissionSlip::count());
    }

    public function test_a_closure_cannot_be_reopened_twice(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $closure = $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);
        $this->service()->reopen($closure, $this->registrar->id);

        $this->expectException(HttpException::class);
        $this->service()->reopen($closure->fresh(), $this->registrar->id);
    }

    public function test_closing_resolves_a_pending_student_request_that_it_fully_covers(): void
    {
        Storage::fake('s3');
        $s = $this->student();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = app(AdmissionSlipRequestService::class)->submit($s->id, ['homeroom:'.$rec->id], 'Fever', null, null);

        $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertStringContainsString('without a new slip', $req->fresh()->decision_note);
        $this->assertSame(0, AdmissionSlipRequest::pending()->count());
    }

    public function test_pending_for_sections_covers_many_sections_and_attributes_each_item(): void
    {
        $other = $this->makeSection('Other-'.uniqid());
        $a = $this->student();
        $this->makeHomeroomRecord($a, '2026-08-12', 'absent');

        $b = $this->makeStudent();
        \App\Models\Registrar\StudentEnrollment::create(['student_id' => $b->id, 'section_id' => $other->id, 'school_year_id' => $this->sy->id, 'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01']);
        $day = \App\Models\HomeroomAttendance\AttendanceDate::create(['section_id' => $other->id, 'date' => '2026-08-12', 'school_year_id' => $this->sy->id, 'taken_by' => $this->registrar->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $day->id, 'student_id' => $b->id, 'status' => 'tardy']);

        $items = $this->service()->pendingForSections([$this->section->id, $other->id]);

        $this->assertCount(2, $items);
        $this->assertSame($this->section->id, $items->firstWhere('student_id', $a->id)['section_id']);
        $this->assertSame($other->id, $items->firstWhere('student_id', $b->id)['section_id']);
        $this->assertCount(1, $this->service()->pending($other->id));
        $this->assertCount(0, $this->service()->pendingForSections([]));
    }

    public function test_the_campus_wide_pending_lookup_does_not_query_per_student_or_per_section(): void
    {
        $countQueries = function (array $sectionIds): int {
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            $this->service()->pendingForSections($sectionIds);
            $n = count(\Illuminate\Support\Facades\DB::getQueryLog());
            \Illuminate\Support\Facades\DB::disableQueryLog();

            return $n;
        };

        $first = $this->student();
        $this->makeHomeroomRecord($first, '2026-08-12', 'absent');
        $this->makeCutClass($first, '2026-08-12', 'cut_class');
        $few = $countQueries([$this->section->id]);

        $ids = [$this->section->id];
        foreach (range(1, 3) as $n) {
            $section = $this->makeSection('Extra-'.$n.uniqid());
            $ids[] = $section->id;
            $student = $this->makeStudent();
            \App\Models\Registrar\StudentEnrollment::create(['student_id' => $student->id, 'section_id' => $section->id, 'school_year_id' => $this->sy->id, 'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01']);
            $day = \App\Models\HomeroomAttendance\AttendanceDate::create(['section_id' => $section->id, 'date' => '2026-08-12', 'school_year_id' => $this->sy->id, 'taken_by' => $this->registrar->id]);
            AttendanceRecord::create(['homeroom_attendance_date_id' => $day->id, 'student_id' => $student->id, 'status' => 'absent']);
            $this->makeCutClass($student, '2026-08-13', 'cut_class', $section);
        }

        $this->assertSame($few, $countQueries($ids), 'Query count must not grow with the number of sections/students.');
        $this->assertCount(8, $this->service()->pendingForSections($ids));
    }

    // ── bulk job ───────────────────────────────────────────────────────────────

    public function test_the_bulk_job_closes_only_the_chosen_quarter(): void
    {
        $this->calendar();
        $s = $this->student();
        $q1 = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $q2 = $this->makeHomeroomRecord($s, '2026-10-12', 'absent');

        (new CloseAdmissionSlipItems(
            [$this->section->id], $this->sy->id, 1,
            ['excused_status' => 'excused', 'reason_code' => 'manual_issued'], $this->registrar->id, 'job-1',
        ))->handle($this->service(), app(QuarterService::class));

        $this->assertSame('excused', $q1->fresh()->excused_status);
        $this->assertSame('n_a', $q2->fresh()->excused_status);
        $this->assertSame(1, AdmissionSlipClosure::where('batch', 'job-1')->count());
        $this->assertSame(1, $this->registrar->notifications()->count());
    }

    public function test_the_bulk_job_is_queued_on_the_bulk_queue(): void
    {
        $job = new CloseAdmissionSlipItems([1], 1, 1, ['excused_status' => 'excused', 'reason_code' => 'manual_issued'], 1, 'x');

        $this->assertSame('bulk', $job->queue);
    }

    // ── HTTP ───────────────────────────────────────────────────────────────────

    public function test_only_the_registrar_can_close(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $payload = ['items' => [$this->closeData($s, '2026-08-12', 'absence')], 'excused_status' => 'excused', 'reason_code' => 'manual_issued'];

        $this->actingAs(User::factory()->create())
            ->post(route('homeroom-attendance.admission-slips.close'), $payload)->assertForbidden();
        $this->assertSame(0, AdmissionSlipClosure::count());

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close'), $payload)->assertRedirect();
        $this->assertSame(1, AdmissionSlipClosure::count());
    }

    public function test_close_requires_a_reason_and_specifics_for_others(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $item = $this->closeData($s, '2026-08-12', 'absence');

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close'), ['items' => [$item], 'excused_status' => 'excused', 'reason_code' => 'others'])
            ->assertSessionHasErrors('reason_other');
        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close'), ['items' => [$item], 'excused_status' => 'bogus', 'reason_code' => 'manual_issued'])
            ->assertSessionHasErrors('excused_status');
        $this->assertSame(0, AdmissionSlipClosure::count());
    }

    public function test_closing_an_already_resolved_item_reports_instead_of_pretending(): void
    {
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $payload = ['items' => [$this->closeData($s, '2026-08-12', 'absence')], 'excused_status' => 'excused', 'reason_code' => 'manual_issued'];
        $this->actingAs($this->registrar)->post(route('homeroom-attendance.admission-slips.close'), $payload);

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close'), $payload)
            ->assertSessionHas('error');
        $this->assertSame(1, AdmissionSlipClosure::count());
    }

    public function test_close_quarter_dispatches_the_bulk_job(): void
    {
        Queue::fake();

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close-quarter'), [
                'quarter' => 1, 'excused_status' => 'excused', 'reason_code' => 'manual_issued',
            ])->assertRedirect();

        Queue::assertPushedOn('bulk', CloseAdmissionSlipItems::class, fn ($job) => $job->quarter === 1 && $job->sectionIds === [$this->section->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('homeroom-attendance.admission-slips.close-quarter'), ['quarter' => 1, 'excused_status' => 'excused', 'reason_code' => 'manual_issued'])
            ->assertForbidden();
    }

    public function test_close_quarter_rejects_an_unknown_section(): void
    {
        Queue::fake();

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slips.close-quarter'), [
                'quarter' => 1, 'section_id' => 999999, 'excused_status' => 'excused', 'reason_code' => 'manual_issued',
            ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_reopen_route_restores_the_item(): void
    {
        $s = $this->student();
        $home = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $closure = $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);

        $this->actingAs(User::factory()->create())
            ->post(route('homeroom-attendance.admission-slip-closures.reopen', $closure))->assertForbidden();

        $this->actingAs($this->registrar)
            ->post(route('homeroom-attendance.admission-slip-closures.reopen', $closure))->assertRedirect();
        $this->assertSame('n_a', $home->fresh()->excused_status);
    }

    // ── index: quarters, sections, auto-loaded pending ─────────────────────────

    public function test_index_loads_pending_for_the_whole_campus_without_picking_a_section(): void
    {
        $this->calendar();
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-10-12', 'absent');

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['quarter' => 2]))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('sectionId', null)->where('quarter', 2)
                ->has('pending', 1)->where('pending.0.section_id', $this->section->id)->where('pending.0.quarter', 2));
    }

    public function test_index_splits_pending_issued_and_closed_by_quarter(): void
    {
        $this->calendar();
        $s = $this->student();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');   // Q1, will be closed
        $this->makeHomeroomRecord($s, '2026-08-13', 'tardy');    // Q1, stays pending
        $this->makeHomeroomRecord($s, '2026-10-12', 'absent');   // Q2, will be issued
        $this->service()->close($this->closeData($s, '2026-08-12', 'absence'), $this->registrar->id);
        $this->service()->issue($this->closeData($s, '2026-10-12', 'absence'), $this->registrar->id, $this->term->id);

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['quarter' => 1]))
            ->assertInertia(fn ($p) => $p->where('quarter', 1)
                ->has('pending', 1)->has('issued', 0)->has('closed', 1)
                ->where('closed.0.reason_label', 'Issued manually (paper slip)')
                ->where('quarters.0.pending', 1)->where('quarters.0.closed', 1)
                ->where('quarters.1.issued', 1)->where('quarters.1.pending', 0));

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['quarter' => 2]))
            ->assertInertia(fn ($p) => $p->has('pending', 0)->has('issued', 1)->has('closed', 0));
    }

    public function test_index_defaults_to_the_quarter_we_are_in(): void
    {
        $this->calendar();
        $this->travelTo('2026-10-20');

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index'))
            ->assertInertia(fn ($p) => $p->where('quarter', 2)->where('quarters.1.is_current', true)->where('quarters.0.is_current', false));
    }

    public function test_index_section_filter_and_section_chip_counts(): void
    {
        $this->calendar();
        $other = $this->makeSection('Other-'.uniqid());
        $a = $this->student();
        $this->makeHomeroomRecord($a, '2026-10-12', 'absent');
        $b = $this->makeStudent();
        \App\Models\Registrar\StudentEnrollment::create(['student_id' => $b->id, 'section_id' => $other->id, 'school_year_id' => $this->sy->id, 'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01']);
        $day = \App\Models\HomeroomAttendance\AttendanceDate::create(['section_id' => $other->id, 'date' => '2026-10-12', 'school_year_id' => $this->sy->id, 'taken_by' => $this->registrar->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $day->id, 'student_id' => $b->id, 'status' => 'tardy']);

        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['quarter' => 2, 'section' => $other->id]))
            ->assertInertia(fn ($p) => $p->has('pending', 1)->where('pending.0.student_id', $b->id)->where('sectionId', $other->id)
                ->where('quarters.1.pending', 1)
                ->where('sections.0.pending', 1)->where('sections.1.pending', 1));
    }

    public function test_index_ignores_a_section_that_is_not_a_listed_homeroom(): void
    {
        $this->actingAs($this->registrar)
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => 999999]))
            ->assertInertia(fn ($p) => $p->where('sectionId', null));
    }
}
