<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationConferenceScheduledMail;
use App\Models\AuditLog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ConferenceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    public function test_release_creates_one_conference_and_plan_per_teacher_and_re_release_keeps_them(): void
    {
        Bus::fake();
        [$teacher, $ids] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 3);
        $period = $this->openedPeriod();
        $this->respondAll($ids, 4);
        $this->finalizePeriod($period);
        $svc = app(ReleaseService::class);

        $svc->release($period, Result::pluck('id')->all(), $this->employee());
        $this->assertSame(1, Conference::count());
        $this->assertSame(1, ImprovementPlan::count());
        $this->assertSame('to_schedule', Conference::first()->status);

        Conference::first()->update(['status' => 'scheduled', 'venue' => 'CID Office']);
        $svc->release($period, Result::pluck('id')->all(), $this->employee());

        $this->assertSame(1, Conference::count());
        $this->assertSame('scheduled', Conference::first()->status);
        $this->assertSame('CID Office', Conference::first()->venue);
    }

    public function test_rows_resolve_the_unit_head_as_auh_or_null_when_the_teacher_heads_the_unit(): void
    {
        [$period, $teachers, $auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $this->assertSame($auh->id, (int) Conference::first()->auh_id);

        [$head] = $this->classFor('Unit Head Teacher', 'Subject X', 2);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'SELF', 'name' => 'Self Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $head->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $head->id)->update(['academic_unit_id' => $unit->id]);

        app(FollowUpService::class)->ensureRows($period, $head->id);

        $this->assertNull(Conference::where('teacher_id', $head->id)->first()->auh_id);
    }

    public function test_ensure_rows_ignores_a_missing_teacher(): void
    {
        $period = $this->period();

        app(FollowUpService::class)->ensureRows($period, 987654321);

        $this->assertSame(0, Conference::count());
    }

    public function test_schedule_notifies_teacher_and_auh_in_app_and_by_email(): void
    {
        Mail::fake();
        [$period, [$teacher], $auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();

        app(ConferenceService::class)->schedule($conference, $this->employee(), '2026-10-20 09:00', 'CID Office');

        $conference->refresh();
        $this->assertSame('scheduled', $conference->status);
        $this->assertSame('2026-10-20 09:00', $conference->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame(1, $teacher->notifications()->count());
        $this->assertSame(1, $auh->notifications()->count());
        Mail::assertSent(TeacherEvaluationConferenceScheduledMail::class, 2);
        Mail::assertSent(TeacherEvaluationConferenceScheduledMail::class, fn ($m) => $m->hasTo($teacher->email));
    }

    public function test_schedule_notifies_the_chiefs_when_there_is_no_auh(): void
    {
        Mail::fake();
        [$period, [$teacher]] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $conference = Conference::first();
        $conference->update(['auh_id' => null]);

        app(ConferenceService::class)->schedule($conference, $chief, '2026-10-20 09:00', null);

        $this->assertSame(1, $chief->notifications()->count());
        $this->assertSame(1, $teacher->notifications()->count());
    }

    public function test_record_requires_a_scheduled_conference_and_stores_trimmed_notes(): void
    {
        $svc = app(ConferenceService::class);
        [$period] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        try {
            $svc->record($conference, $chief, 'Too early');
            $this->fail('record() before scheduling should throw');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Schedule', $e->getMessage());
        }

        Mail::fake();
        $svc->schedule($conference, $chief, '2026-10-20 09:00', 'CID Office');
        $svc->record($conference->fresh(), $chief, "  Discussed pacing.  \n", '2026-10-20 10:15');

        $conference->refresh();
        $this->assertSame('held', $conference->status);
        $this->assertSame('Discussed pacing.', $conference->notes);
        $this->assertSame($chief->id, (int) $conference->conducted_by);
        $this->assertSame('2026-10-20 10:15', $conference->held_at->format('Y-m-d H:i'));
    }

    public function test_acknowledge_is_only_for_the_teacher_after_the_conference_was_held(): void
    {
        Mail::fake();
        $svc = app(ConferenceService::class);
        [$period, [$teacher, $other]] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $conference = Conference::where('teacher_id', $teacher->id)->first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        try {
            $svc->acknowledge($conference, $teacher, 'ok');
            $this->fail('cannot acknowledge before the conference is held');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not been held', $e->getMessage());
        }

        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->record($conference->fresh(), $chief, 'Notes');

        try {
            $svc->acknowledge($conference->fresh(), $other, 'not mine');
            $this->fail('another teacher cannot acknowledge');
        } catch (PlanForbiddenException) {
            $this->assertNull($conference->fresh()->teacher_ack_at);
        }

        $svc->acknowledge($conference->fresh(), $teacher, '  Thank you  ');
        $this->assertNotNull($conference->fresh()->teacher_ack_at);
        $this->assertSame('Thank you', $conference->fresh()->teacher_comment);
    }

    public function test_cancel_and_reschedule_rules(): void
    {
        Mail::fake();
        $svc = app(ConferenceService::class);
        [$period] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->cancel($conference->fresh());
        $this->assertSame('cancelled', $conference->fresh()->status);
        $this->assertNull($conference->fresh()->scheduled_at);

        $svc->schedule($conference->fresh(), $chief, '2026-10-22 09:00', 'Library'); // cancelled can be rescheduled
        $svc->record($conference->fresh(), $chief, 'Notes');

        $this->expectException(\DomainException::class);
        $svc->schedule($conference->fresh(), $chief, '2026-10-30 09:00', null); // held cannot
    }

    public function test_notes_are_visible_only_to_the_teacher_their_auh_and_the_cid(): void
    {
        Mail::fake();
        [$period, [$teacher, $otherTeacher], $auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $svc = app(ConferenceService::class);
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan']);
        $hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $conference = Conference::where('teacher_id', $teacher->id)->first();
        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->record($conference->fresh(), $chief, 'Confidential discussion');
        $conference = $conference->fresh();

        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $teacher));
        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $auh));
        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $chief));
        $this->assertNull($svc->notesFor($conference, $otherTeacher));
        $this->assertNull($svc->notesFor($conference, $otherAuh));
        $this->assertNull($svc->notesFor($conference, $hr));
        $this->assertFalse($svc->canViewNotes($conference, $hr));
        $this->assertSame(3, AuditLog::where('action', 'teacher_eval.conference.notes_view')->count()); // only allowed views are logged
    }
}
