<?php

namespace Tests\Feature\ClassRecord;

use App\Jobs\NotifyWatApprovedStudentsJob;
use App\Mail\ClassRecord\WatNoticeMail;
use App\Mail\ClassRecord\WatStudentRescheduleMail;
use App\Mail\ClassRecord\WatStudentScheduleMail;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\WatReschedule;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\Section;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\ClassRecord\WatReviewService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * Teacher reschedule requests in the Weekly Assessment Tracker: later dates only, the coordinator must accept,
 * students are told at request time and again once the move is final, and a signed week is regenerated and
 * re-signed through the whole chain. W = week of Mon 2025-09-15, W2 = week of Mon 2025-09-22.
 */
class WatRescheduleTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private const W = '2025-09-15';

    private Section $section;
    private User $teacher;
    private User $coordinator;
    private User $acidaa;
    private User $cid;
    private ClassRecord $record;
    private ClassRecordQuarter $quarter;
    private int $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        NotifyWatApprovedStudentsJob::$pauseMicroseconds = 0;
        Carbon::setTestNow('2025-09-09 10:00:00');

        $this->section = $this->makeSection();
        $this->teacher = User::factory()->create(['name' => 'Ms. Reyes']);
        $this->record = $this->makeRecord($this->teacher, $this->section);
        $this->quarter = $this->makeQuarter($this->record, 1);
        $this->coordinator = $this->makeCoordinator($this->section);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();

        $this->alice = DB::table('students')->insertGetId([
            'lastname' => 'Santos', 'firstname' => 'ALICE', 'middlename' => 'X', 'sex' => 'F', 'batch' => '2026',
            'student_email' => 'alice@crc.pshs.edu.ph',
        ]);
        StudentEnrollment::create([
            'student_id' => $this->alice, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'status' => 'enrolled', 'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-06-15',
        ]);
        ClassRecordStudent::create([
            'class_record_quarter_id' => $this->quarter->id, 'student_id' => $this->alice,
            'family_name' => 'F', 'given_name' => 'G', 'sequence_number' => 1, 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        NotifyWatApprovedStudentsJob::$pauseMicroseconds = 200_000;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plotQuiz(string $date = '2025-09-16'): ClassRecordAssessment
    {
        $this->actingAs($this->teacher)->postJson("/api/v1/class-records/{$this->record->id}/quarters/1/assessments", ['assessments' => [[
            'grading_category_id' => $this->category->id, 'assessment_number' => 1, 'title' => 'Quiz 1',
            'is_graded' => true, 'activity_date' => $date, 'max_score' => 20,
        ]]])->assertOk();

        return ClassRecordAssessment::where('title', 'Quiz 1')->firstOrFail();
    }

    private function request(ClassRecordAssessment $a, string $from, string $to, ?User $as = null, string $reason = 'suspension')
    {
        return $this->actingAs($as ?? $this->teacher)->postJson('/class-records/wat/reschedules', [
            'assessment_id' => $a->id, 'from_date' => $from, 'to_date' => $to, 'reason_code' => $reason,
        ]);
    }

    private function review(): WatReview
    {
        return WatReview::where('section_id', $this->section->id)->where('week_start', self::W)->firstOrFail();
    }

    private function coordinatorSigns(): void
    {
        $this->actingAs($this->coordinator)->post('/class-records/wat/coordinator-review', [
            'section_id' => $this->section->id, 'week_start' => self::W,
        ])->assertRedirect();
    }

    private function inboxApprove(User $user, WatReview $review): void
    {
        $this->actingAs($user)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();
    }

    private function phases(): array
    {
        return Mail::sent(WatStudentRescheduleMail::class)->map(fn ($m) => $m->phase)->values()->all();
    }

    public function test_only_later_weekdays_are_accepted_and_the_date_does_not_move_on_request(): void
    {
        $quiz = $this->plotQuiz();

        $this->request($quiz, '2025-09-16', '2025-09-15')->assertStatus(422);   // earlier
        $this->request($quiz, '2025-09-16', '2025-09-16')->assertStatus(422);   // same day
        $this->request($quiz, '2025-09-16', '2025-09-20')->assertStatus(422);   // Saturday
        $this->request($quiz, '2025-09-16', '2025-09-18')->assertCreated();

        $this->assertSame(['2025-09-16'], $quiz->fresh()->activityDateStrings()->all());
        $this->assertSame(WatReschedule::STATUS_PENDING, WatReschedule::firstOrFail()->status);
        $this->request($quiz, '2025-09-16', '2025-09-19')->assertStatus(422);   // one open request per date
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->coordinator));
    }

    public function test_only_the_subject_teacher_may_file_and_only_the_coordinator_may_decide(): void
    {
        $quiz = $this->plotQuiz();
        $stranger = User::factory()->create();

        $this->request($quiz, '2025-09-16', '2025-09-18', $stranger)->assertForbidden();
        $this->request($quiz, '2025-09-16', '2025-09-18')->assertCreated();
        $id = WatReschedule::value('id');

        $this->actingAs($this->teacher)->post("/class-records/wat/reschedules/{$id}/accept")->assertForbidden();
        $this->actingAs($stranger)->post("/class-records/wat/reschedules/{$id}/reject", ['reason' => 'no'])->assertForbidden();
        $this->assertSame(['2025-09-16'], $quiz->fresh()->activityDateStrings()->all());
    }

    public function test_scores_already_entered_block_a_reschedule(): void
    {
        $quiz = $this->plotQuiz();
        $student = ClassRecordStudent::firstOrFail();
        ClassRecordScore::create(['class_record_assessment_id' => $quiz->id, 'class_record_student_id' => $student->id, 'score' => 15]);

        $this->request($quiz, '2025-09-16', '2025-09-18')->assertStatus(422);
    }

    public function test_accepting_in_an_unsigned_week_moves_the_date_without_a_revision_or_student_mail(): void
    {
        $quiz = $this->plotQuiz();
        $this->request($quiz, '2025-09-16', '2025-09-23')->assertCreated();
        $id = WatReschedule::value('id');

        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/accept")->assertRedirect();

        $this->assertSame(['2025-09-23'], $quiz->fresh()->activityDateStrings()->all());
        $this->assertSame(WatReschedule::STATUS_ACCEPTED, WatReschedule::firstOrFail()->status);
        $this->assertSame(0, WatReview::whereNotNull('revision_pending_at')->count());
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->teacher));
        $this->assertSame([], $this->phases());   // students never heard the original date
    }

    public function test_declining_leaves_the_date_and_tells_the_teacher(): void
    {
        $quiz = $this->plotQuiz();
        $this->request($quiz, '2025-09-16', '2025-09-18')->assertCreated();
        $id = WatReschedule::value('id');

        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/reject")->assertSessionHasErrors('reason');
        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/reject", ['reason' => 'Too close to the long test.'])->assertRedirect();

        $this->assertSame(['2025-09-16'], $quiz->fresh()->activityDateStrings()->all());
        $this->assertSame(WatReschedule::STATUS_REJECTED, WatReschedule::firstOrFail()->status);
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->teacher) && str_contains($m->mailSubject, 'declined'));
        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/accept")->assertStatus(409);
    }

    public function test_signed_week_full_flow_notifies_students_twice_and_runs_the_chain_again(): void
    {
        $quiz = $this->plotQuiz();
        $this->coordinatorSigns();
        $review = $this->review();
        $this->inboxApprove($this->acidaa, $review);
        $this->inboxApprove($this->cid, $review);
        $this->assertSame(WatReview::STATUS_APPROVED, $review->fresh()->status);
        Mail::assertSent(WatStudentScheduleMail::class, 1);

        // teacher asks; students hear it is pending; the approved week is untouched
        $this->request($quiz, '2025-09-16', '2025-09-23', null, 'teacher_absence')->assertCreated();
        $this->assertSame(['requested'], $this->phases());
        $this->assertSame(['2025-09-16'], $quiz->fresh()->activityDateStrings()->all());

        // coordinator accepts: date moves, the signed week is flagged, students are NOT told "confirmed" yet
        $id = WatReschedule::value('id');
        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/accept")->assertRedirect();
        $this->assertSame(['2025-09-23'], $quiz->fresh()->activityDateStrings()->all());
        $this->assertNotNull($this->review()->revision_pending_at);
        $this->assertSame(['requested'], $this->phases());

        // generate the updated WAT: new cycle, amended, teachers stay locked
        $this->actingAs($this->coordinator)->post('/class-records/wat/generate-revision', [
            'section_id' => $this->section->id, 'week_start' => self::W,
        ])->assertRedirect();
        $review = $this->review();
        $this->assertSame(WatReview::STATUS_AMENDED, $review->status);
        $this->assertSame(1, (int) $review->revision_no);
        $this->assertSame(2, (int) $review->cycle);
        $this->assertTrue($review->isLocked());

        // coordinator signs again → ACIDAA → CID; students are confirmed only now, and not re-mailed the whole week
        $this->coordinatorSigns();
        $this->assertNull($this->review()->revision_pending_at);
        $this->assertSame(['requested'], $this->phases());
        $review = $this->review();
        $this->inboxApprove($this->acidaa, $review);
        $this->inboxApprove($this->cid, $review);

        $this->assertSame(['requested', 'confirmed'], $this->phases());
        Mail::assertSent(WatStudentScheduleMail::class, 1);
        $this->assertNotNull(WatReschedule::firstOrFail()->students_confirmed_at);
    }

    public function test_acidaa_cannot_approve_a_week_with_a_pending_revision(): void
    {
        $quiz = $this->plotQuiz();
        $this->coordinatorSigns();
        $this->request($quiz, '2025-09-16', '2025-09-18')->assertCreated();
        $id = WatReschedule::value('id');
        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/accept")->assertRedirect();

        try {
            app(WatReviewService::class)->approve($this->review(), $this->acidaa, null);
            $this->fail('approve() should be blocked while a revision is pending');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_declining_a_request_students_were_told_about_sends_a_correction(): void
    {
        $quiz = $this->plotQuiz();
        $this->coordinatorSigns();
        $this->request($quiz, '2025-09-16', '2025-09-18')->assertCreated();
        $id = WatReschedule::value('id');

        $this->actingAs($this->coordinator)->post("/class-records/wat/reschedules/{$id}/reject", ['reason' => 'Keep the date.'])->assertRedirect();

        $this->assertSame(['requested', 'declined'], $this->phases());
    }
}
