<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\ActivityAttendanceService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * An Activity absence (a student on the roster who missed a session the activity held) needs a Class Admission Slip.
 * A same-day whole-day absence slip covers it; activities logged before the cutoff never resurface.
 */
class ActivityAdmissionSlipTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DATE = '2026-11-20';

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

    private function log(string $title = 'Intramurals', string $date = self::DATE, string $session = 'whole'): ActivityLog
    {
        return ActivityLog::create([
            'section_id' => $this->section->id, 'title' => $title, 'activity_date' => $date,
            'session' => $session, 'created_by' => User::factory()->create()->id,
        ]);
    }

    private function record(ActivityLog $log, Student $s, string $am = 'present', string $pm = 'present'): ActivityRecord
    {
        return ActivityRecord::create([
            'homeroom_activity_log_id' => $log->id, 'student_id' => $s->id, 'am_status' => $am, 'pm_status' => $pm,
        ]);
    }

    private function pending(Student $s): Collection
    {
        return app(AdmissionSlipService::class)->pendingForStudent($s->id);
    }

    private function issue(Student $s, string $type = 'activity_absence', string $excused = 'unexcused', string $date = self::DATE): AdmissionSlip
    {
        return app(AdmissionSlipService::class)->issue([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => $date,
            'infraction_type' => $type, 'excused_status' => $excused,
        ], $this->makeRegistrar()->id, $this->term->id);
    }

    public function test_an_absent_session_is_pending_but_present_and_unlisted_students_are_not(): void
    {
        $absent = $this->enrolledStudent();
        $present = $this->enrolledStudent();
        $notOnRoster = $this->enrolledStudent();
        $log = $this->log();
        $rec = $this->record($log, $absent, 'absent', 'present');
        $this->record($log, $present);

        $items = $this->pending($absent);
        $this->assertCount(1, $items);
        $this->assertSame('activity:'.$rec->id, $items[0]['item_key']);
        $this->assertSame('activity', $items[0]['type']);
        $this->assertSame('activity_absence', $items[0]['infraction_type']);
        $this->assertSame(['Activity: Intramurals'], $items[0]['subjects']);
        $this->assertCount(0, $this->pending($present));
        $this->assertCount(0, $this->pending($notOnRoster));
        $this->assertSame(['activity:'.$rec->id], app(AdmissionSlipService::class)->pending($this->section->id)->pluck('item_key')->all());
    }

    public function test_activities_before_the_cutoff_never_resurface(): void
    {
        $s = $this->enrolledStudent();
        $this->record($this->log('Old', '2026-10-01'), $s, 'absent', 'absent');

        $this->assertCount(0, $this->pending($s));
    }

    public function test_a_session_the_activity_did_not_hold_is_not_an_absence(): void
    {
        $s = $this->enrolledStudent();
        $this->record($this->log('Morning talk', self::DATE, 'am'), $s, 'present', 'absent');

        $this->assertCount(0, $this->pending($s));
    }

    public function test_two_activities_the_same_day_make_one_item(): void
    {
        $s = $this->enrolledStudent();
        $this->record($this->log('A', self::DATE, 'am'), $s, 'absent', 'present');
        $this->record($this->log('B', self::DATE, 'pm'), $s, 'present', 'absent');

        $this->assertCount(1, $this->pending($s));
    }

    public function test_a_pending_whole_day_absence_covers_the_activity(): void
    {
        $s = $this->enrolledStudent();
        $home = $this->makeHomeroomRecord($s, self::DATE, 'absent');
        $this->record($this->log(), $s, 'absent', 'absent');

        $this->assertSame(['homeroom:'.$home->id], $this->pending($s)->pluck('item_key')->all());
    }

    public function test_a_whole_day_tardy_does_not_cover_the_activity(): void
    {
        $s = $this->enrolledStudent();
        $home = $this->makeHomeroomRecord($s, self::DATE, 'tardy');
        $rec = $this->record($this->log(), $s, 'absent', 'present');

        $this->assertEqualsCanonicalizing(
            ['homeroom:'.$home->id, 'activity:'.$rec->id],
            $this->pending($s)->pluck('item_key')->all(),
        );
    }

    public function test_the_slip_resolves_every_activity_record_that_day_with_no_subject_teachers(): void
    {
        $s = $this->enrolledStudent();
        $first = $this->record($this->log('A', self::DATE, 'am'), $s, 'absent', 'present');
        $second = $this->record($this->log('B', self::DATE, 'pm'), $s, 'present', 'absent');

        $slip = $this->issue($s);

        $this->assertSame(2, $slip->offense_count);
        $this->assertSame([], $slip->subjects_snapshot);
        $this->assertSame('Absence (Activity)', $slip->infraction_type_label);
        $this->assertSame('session/s', $slip->offense_unit_label);
        $this->assertSame('Activity: A', $slip->event_label);
        foreach ([$first, $second] as $rec) {
            $rec->refresh();
            $this->assertSame($slip->id, $rec->admission_slip_id);
            $this->assertSame('unexcused', $rec->excused_status);
        }
        $this->assertCount(0, $this->pending($s));
    }

    public function test_issuing_twice_is_refused(): void
    {
        $s = $this->enrolledStudent();
        $this->record($this->log(), $s, 'absent', 'absent');
        $this->issue($s);

        $this->expectException(HttpException::class);
        $this->issue($s);
    }

    public function test_a_whole_day_absence_slip_stamps_the_activity_too(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'absent');
        $rec = $this->record($this->log(), $s, 'absent', 'absent');

        $slip = $this->issue($s, 'absence', 'excused');

        $rec->refresh();
        $this->assertSame($slip->id, $rec->admission_slip_id);
        $this->assertSame('excused', $rec->excused_status);
    }

    public function test_voiding_the_slip_returns_the_record_to_pending(): void
    {
        $s = $this->enrolledStudent();
        $rec = $this->record($this->log(), $s, 'absent', 'absent');
        $slip = $this->issue($s);

        app(AdmissionSlipService::class)->void($slip, $this->makeRegistrar()->id, 'Wrong student');

        $rec->refresh();
        $this->assertNull($rec->admission_slip_id);
        $this->assertSame('n_a', $rec->excused_status);
        $this->assertCount(1, $this->pending($s));
    }

    public function test_an_absence_logged_after_the_slip_rides_on_it(): void
    {
        $s = $this->enrolledStudent();
        $this->record($this->log('A', self::DATE, 'am'), $s, 'absent', 'present');
        $slip = $this->issue($s, 'activity_absence', 'excused');

        $late = $this->record($this->log('B', self::DATE, 'pm'), $s, 'present', 'absent');
        app(AdmissionSlipService::class)->linkActivityToExistingSlip($late->fresh()->load('activityLog'), self::DATE);

        $late->refresh();
        $this->assertSame($slip->id, $late->admission_slip_id);
        $this->assertSame('excused', $late->excused_status);
    }

    public function test_a_resolved_record_cannot_be_edited_or_its_activity_deleted(): void
    {
        $s = $this->enrolledStudent();
        $log = $this->log();
        $this->record($log, $s, 'absent', 'absent');
        $this->issue($s);

        $service = app(ActivityAttendanceService::class);
        try {
            $service->update($log->fresh(), $this->sy->id, 'Intramurals', self::DATE, false, 'whole', User::factory()->create()->id, [
                ['student_id' => $s->id, 'am_status' => 'present', 'pm_status' => 'present'],
            ]);
            $this->fail('Editing a resolved record should be refused.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->expectException(HttpException::class);
        $service->delete($log->fresh());
    }

    public function test_an_unchanged_resolved_record_can_still_be_saved_with_a_new_title(): void
    {
        $s = $this->enrolledStudent();
        $log = $this->log();
        $this->record($log, $s, 'absent', 'absent');
        $this->issue($s);

        app(ActivityAttendanceService::class)->update($log->fresh(), $this->sy->id, 'Renamed', self::DATE, false, 'whole', User::factory()->create()->id, [
            ['student_id' => $s->id, 'am_status' => 'absent', 'pm_status' => 'absent'],
        ]);

        $this->assertSame('Renamed', $log->fresh()->title);
    }
}
