<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\FlagAttendanceDate;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\FlagGridService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * Flag Ceremony / Flag Retreat absences and tardies need a Class Admission Slip. A record the same
 * day's whole-day homeroom slip covers rides on that slip instead of asking for a second one.
 */
class FlagAdmissionSlipTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DATE = '2026-08-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    private function enrolledStudent(): Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);

        return $s;
    }

    private function flagRecord(Student $s, string $event, string $status, string $date = self::DATE): FlagAttendanceRecord
    {
        $day = FlagAttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'event_type' => $event, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => User::factory()->create()->id],
        );

        return FlagAttendanceRecord::create([
            'homeroom_flag_attendance_date_id' => $day->id, 'student_id' => $s->id, 'status' => $status,
        ]);
    }

    private function issue(Student $s, string $type, string $excused = 'excused', ?User $by = null, string $date = self::DATE): AdmissionSlip
    {
        return app(AdmissionSlipService::class)->issue([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => $date,
            'infraction_type' => $type, 'excused_status' => $excused,
        ], ($by ?? $this->makeRegistrar())->id, $this->term->id);
    }

    private function pending(Student $s): \Illuminate\Support\Collection
    {
        return app(AdmissionSlipService::class)->pendingForStudent($s->id);
    }

    public function test_flag_absence_and_tardy_are_pending_for_both_events_and_both_queues(): void
    {
        $a = $this->enrolledStudent();
        $b = $this->enrolledStudent();
        $present = $this->enrolledStudent();
        $ceremonyAbsent = $this->flagRecord($a, 'flag_ceremony', 'absent');
        $retreatTardy = $this->flagRecord($b, 'flag_retreat', 'tardy');
        $this->flagRecord($present, 'flag_ceremony', 'present');

        $forA = $this->pending($a);
        $this->assertCount(1, $forA);
        $this->assertSame('flag:'.$ceremonyAbsent->id, $forA[0]['item_key']);
        $this->assertSame('flag', $forA[0]['type']);
        $this->assertSame('flag_ceremony_absence', $forA[0]['infraction_type']);
        $this->assertSame(['Flag Ceremony'], $forA[0]['subjects']);
        $this->assertSame(self::DATE, $forA[0]['date']);

        $this->assertSame('flag_retreat_tardy', $this->pending($b)[0]['infraction_type']);
        $this->assertCount(0, $this->pending($present));

        $registrarQueue = app(AdmissionSlipService::class)->pending($this->section->id);
        $this->assertEqualsCanonicalizing(
            ['flag:'.$ceremonyAbsent->id, 'flag:'.$retreatTardy->id],
            $registrarQueue->pluck('item_key')->all(),
        );
    }

    public function test_flag_records_fold_into_a_pending_whole_day_absence(): void
    {
        $s = $this->enrolledStudent();
        $home = $this->makeHomeroomRecord($s, self::DATE, 'absent');
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $this->flagRecord($s, 'flag_retreat', 'absent');

        $items = $this->pending($s);

        $this->assertSame(['homeroom:'.$home->id], $items->pluck('item_key')->all());
    }

    public function test_whole_day_tardy_covers_the_ceremony_but_not_the_retreat(): void
    {
        $s = $this->enrolledStudent();
        $home = $this->makeHomeroomRecord($s, self::DATE, 'tardy');
        $this->flagRecord($s, 'flag_ceremony', 'absent');
        $retreat = $this->flagRecord($s, 'flag_retreat', 'tardy');

        $this->assertEqualsCanonicalizing(
            ['homeroom:'.$home->id, 'flag:'.$retreat->id],
            $this->pending($s)->pluck('item_key')->all(),
        );
    }

    public function test_flag_on_another_day_is_not_folded(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $flag = $this->flagRecord($s, 'flag_ceremony', 'absent');

        $this->assertContains('flag:'.$flag->id, $this->pending($s)->pluck('item_key')->all());
    }

    public function test_standalone_flag_slip_resolves_the_record_and_has_no_subject_teachers(): void
    {
        $s = $this->enrolledStudent();
        $record = $this->flagRecord($s, 'flag_retreat', 'absent');
        $other = $this->flagRecord($s, 'flag_ceremony', 'tardy');

        $slip = $this->issue($s, 'flag_retreat_absence', 'unexcused');

        $this->assertSame(1, $slip->offense_count);
        $this->assertSame([], $slip->subjects_snapshot);
        $this->assertSame('Flag Retreat', $slip->flag_event_label);
        $this->assertSame('Absence (Flag Retreat)', $slip->infraction_type_label);
        $this->assertSame('time/s', $slip->offense_unit_label);
        $record->refresh();
        $this->assertSame('unexcused', $record->excused_status);
        $this->assertSame($slip->id, $record->admission_slip_id);
        // Only the record the slip is about is touched.
        $this->assertSame('n_a', $other->fresh()->excused_status);
        $this->assertSame(['flag:'.$other->id], $this->pending($s)->pluck('item_key')->all());
    }

    public function test_a_flag_record_cannot_be_issued_twice(): void
    {
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $this->issue($s, 'flag_ceremony_tardy');

        $this->expectException(HttpException::class);
        $this->issue($s, 'flag_ceremony_tardy');
    }

    public function test_whole_day_absence_slip_carries_the_flag_records_with_it(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'absent');
        $ceremony = $this->flagRecord($s, 'flag_ceremony', 'absent');
        $retreat = $this->flagRecord($s, 'flag_retreat', 'tardy');
        $otherDay = $this->flagRecord($s, 'flag_ceremony', 'absent', '2026-08-17');

        $slip = $this->issue($s, 'absence', 'excused');

        foreach ([$ceremony, $retreat] as $r) {
            $this->assertSame('excused', $r->fresh()->excused_status);
            $this->assertSame($slip->id, $r->fresh()->admission_slip_id);
        }
        $this->assertNull($otherDay->fresh()->admission_slip_id);
        $this->assertSame(['flag:'.$otherDay->id], $this->pending($s)->pluck('item_key')->all());
    }

    public function test_whole_day_tardy_slip_carries_only_the_ceremony(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'tardy');
        $ceremony = $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $retreat = $this->flagRecord($s, 'flag_retreat', 'tardy');

        $slip = $this->issue($s, 'tardy', 'unexcused');

        $this->assertSame($slip->id, $ceremony->fresh()->admission_slip_id);
        $this->assertNull($retreat->fresh()->admission_slip_id);
    }

    public function test_flag_saved_after_the_whole_day_slip_is_linked_to_it(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'absent');
        $slip = $this->issue($s, 'absence', 'unexcused');

        $grid = app(FlagGridService::class);
        $adviser = User::factory()->create();
        $grid->addDate($this->section, $this->sy, 'flag_ceremony', self::DATE, $adviser->id);
        $grid->saveCells($this->section, $this->sy, 'flag_ceremony', $adviser->id, [
            ['date' => self::DATE, 'student_id' => $s->id, 'status' => 'absent'],
        ]);

        $record = FlagAttendanceRecord::where('student_id', $s->id)->first();
        $this->assertSame($slip->id, $record->admission_slip_id);
        $this->assertSame('unexcused', $record->excused_status);
        $this->assertCount(0, $this->pending($s));
    }

    public function test_a_resolved_flag_cell_is_read_only_but_remarks_can_still_be_edited(): void
    {
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'absent');
        $this->issue($s, 'flag_ceremony_absence', 'excused');

        $grid = app(FlagGridService::class);
        $adviser = User::factory()->create();

        try {
            $grid->saveCells($this->section, $this->sy, 'flag_ceremony', $adviser->id, [
                ['date' => self::DATE, 'student_id' => $s->id, 'status' => 'present'],
            ]);
            $this->fail('Changing a slipped record back to Present must be refused.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('absent', FlagAttendanceRecord::first()->status);

        $grid->saveCells($this->section, $this->sy, 'flag_ceremony', $adviser->id, [
            ['date' => self::DATE, 'student_id' => $s->id, 'status' => 'absent', 'remarks' => 'Sick'],
        ]);
        $record = FlagAttendanceRecord::first();
        $this->assertSame('Sick', $record->remarks);
        $this->assertSame('excused', $record->excused_status);
    }

    public function test_an_unresolved_flag_cell_can_still_be_corrected(): void
    {
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'absent');

        app(FlagGridService::class)->saveCells($this->section, $this->sy, 'flag_ceremony', User::factory()->create()->id, [
            ['date' => self::DATE, 'student_id' => $s->id, 'status' => 'present'],
        ]);

        $this->assertSame('present', FlagAttendanceRecord::first()->status);
        $this->assertCount(0, $this->pending($s));
    }

    public function test_grid_cells_expose_the_slip_state(): void
    {
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $slip = $this->issue($s, 'flag_ceremony_tardy', 'unexcused');

        $grid = app(FlagGridService::class)->build($this->section, $this->sy, 'flag_ceremony', null);
        $cell = $grid['students'][0]['cells'][self::DATE];

        $this->assertSame('unexcused', $cell['excused']);
        $this->assertSame($slip->id, $cell['slip_id']);
    }

    public function test_student_request_for_a_flag_item_is_approved_into_a_flag_slip(): void
    {
        $registrar = $this->makeRegistrar();
        $s = $this->enrolledStudent();
        $record = $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $svc = app(AdmissionSlipRequestService::class);

        $request = $svc->submit($s->id, ['flag:'.$record->id], 'Heavy traffic', null, null);
        $this->assertSame('flag_ceremony_tardy', $request->items[0]['infraction_type']);

        $svc->approve($request, $registrar->id, 'excused');

        $slip = AdmissionSlip::where('student_id', $s->id)->sole();
        $this->assertSame('flag_ceremony_tardy', $slip->infraction_type);
        $this->assertSame($slip->id, $record->fresh()->admission_slip_id);
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_request_filed_for_a_flag_item_is_matched_to_the_whole_day_slip_that_later_absorbs_it(): void
    {
        $registrar = $this->makeRegistrar();
        $s = $this->enrolledStudent();
        $record = $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $svc = app(AdmissionSlipRequestService::class);
        $request = $svc->submit($s->id, ['flag:'.$record->id], 'Late', null, null);

        // The adviser then logs the whole day: the flag now rides on the homeroom tardy.
        $this->makeHomeroomRecord($s, self::DATE, 'tardy');
        $svc->approve($request, $registrar->id, 'excused');

        $slip = AdmissionSlip::where('student_id', $s->id)->sole();
        $this->assertSame('tardy', $slip->infraction_type);
        $this->assertSame($slip->id, $record->fresh()->admission_slip_id);
        $this->assertCount(0, $this->pending($s));
    }

    public function test_flag_slip_prints_for_the_registrar(): void
    {
        $registrar = $this->makeRegistrar();
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'absent');
        $slip = $this->issue($s, 'flag_ceremony_absence', 'excused', $registrar);

        $this->actingAs($registrar)
            ->get(route('homeroom-attendance.admission-slips.print', $slip))
            ->assertOk();
    }
}
