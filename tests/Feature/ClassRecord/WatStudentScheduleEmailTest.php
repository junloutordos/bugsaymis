<?php

namespace Tests\Feature\ClassRecord;

use App\Jobs\NotifyWatApprovedStudentsJob;
use App\Mail\ClassRecord\WatStudentScheduleMail;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\WatReview;
use App\Models\FacultyLoading\Section;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\ClassRecord\WatReviewService;
use App\Services\ClassRecord\WatStudentScheduleService;
use App\Services\StudentAttendance\StudentPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * When the CID Chief approves a section's Weekly Assessment Tracker, each student of that section is
 * emailed their own schedule for the week — students only, email only, and only when the approval
 * lands on or before the Monday of that week.
 *
 * Calendar: W = week of Mon 2025-09-15; "now" is Tue 2025-09-09 unless a test moves it.
 */
class WatStudentScheduleEmailTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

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

    private int $alice;   // enrolled, on the roster, has an email
    private int $bob;     // enrolled, NOT on the roster of anything plotted
    private int $carl;    // enrolled, on the roster, but has no email address
    private int $dina;    // on the roster, but enrolled in a different section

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

        $other = $this->makeSection();
        $this->alice = $this->student('Santos', 'ALICE', 'alice@crc.pshs.edu.ph');
        $this->bob = $this->student('Cruz', 'BOB', 'bob@crc.pshs.edu.ph');
        $this->carl = $this->student('Lim', 'CARL', null);
        $this->dina = $this->student('Ong', 'DINA', 'dina@crc.pshs.edu.ph');
        foreach ([$this->alice, $this->bob, $this->carl] as $id) {
            $this->enroll($id, $this->section);
        }
        $this->enroll($this->dina, $other);
        foreach ([$this->alice, $this->carl, $this->dina] as $i => $id) {
            $this->rosterIn($this->quarter, $id, $i + 1);
        }
    }

    protected function tearDown(): void
    {
        NotifyWatApprovedStudentsJob::$pauseMicroseconds = 200_000;
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function student(string $last, string $first, ?string $email): int
    {
        return DB::table('students')->insertGetId([
            'lastname' => $last, 'firstname' => $first, 'middlename' => 'X', 'sex' => 'M', 'batch' => '2026',
            'student_email' => $email,
        ]);
    }

    private function enroll(int $studentId, Section $section): void
    {
        StudentEnrollment::create([
            'student_id' => $studentId, 'section_id' => $section->id, 'school_year_id' => $this->sy->id,
            'status' => 'enrolled', 'grade_level' => $section->levelid, 'enrollment_date' => '2025-06-15',
        ]);
    }

    private function rosterIn(ClassRecordQuarter $quarter, int $studentId, int $seq): void
    {
        ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $studentId,
            'family_name' => 'F'.$seq, 'given_name' => 'G'.$seq, 'sequence_number' => $seq, 'is_active' => true,
        ]);
    }

    private function plot(User $user, ClassRecord $record, array $rows)
    {
        $payload = collect($rows)->values()->map(fn ($r, $i) => [
            'grading_category_id' => $this->category->id, 'assessment_number' => $i + 1, 'title' => $r['title'],
            'is_graded' => true, 'activity_date' => $r['date'], 'max_score' => 20,
        ])->all();

        return $this->actingAs($user)->postJson("/api/v1/class-records/{$record->id}/quarters/1/assessments", ['assessments' => $payload]);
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

    private function approveThroughTheChain(): WatReview
    {
        $this->coordinatorSigns();
        $review = $this->review();
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();
        $this->actingAs($this->cid)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        return $this->review();
    }

    private function bellText(User $user): string
    {
        return $user->fresh()->notifications->map(fn ($n) => json_encode($n->data))->implode(' ');
    }

    private function mailsFor(string $address)
    {
        return Mail::sent(WatStudentScheduleMail::class, fn ($m) => $m->hasTo($address));
    }

    // ── tests ─────────────────────────────────────────────────────────────────

    public function test_cid_approval_emails_each_enrolled_rostered_student_their_own_schedule(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->approveThroughTheChain();

        Mail::assertSent(WatStudentScheduleMail::class, 1);
        $this->assertCount(1, $this->mailsFor('alice@crc.pshs.edu.ph'));
        // not on any roster / not enrolled in this section / no address → nothing sent
        $this->assertCount(0, $this->mailsFor('bob@crc.pshs.edu.ph'));
        $this->assertCount(0, $this->mailsFor('dina@crc.pshs.edu.ph'));

        $review = $this->review();
        $this->assertSame(1, (int) $review->students_notified_cycle);
        $this->assertNotNull($review->students_notified_at);
    }

    public function test_email_lists_only_that_students_assessments_and_leaks_no_scores_and_escapes_titles(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => '<b>Quiz</b> 1', 'date' => '2025-09-16']])->assertOk();

        // an elective-style second class record in the same section that only Alice sits in
        $electiveTeacher = User::factory()->create(['name' => 'Mr. Tan']);
        $elective = $this->makeRecord($electiveTeacher, $this->section);
        $electiveQuarter = $this->makeQuarter($elective, 1);
        $this->rosterIn($electiveQuarter, $this->alice, 1);
        $this->plot($electiveTeacher, $elective, [['title' => 'Lab Report', 'date' => '2025-09-17']])->assertOk();

        $this->approveThroughTheChain();

        $alice = $this->mailsFor('alice@crc.pshs.edu.ph')->first();
        $html = $alice->render();
        $this->assertStringContainsString('Lab Report', $html);
        $this->assertStringContainsString('Mr. Tan', $html);
        $this->assertStringContainsString('&lt;b&gt;Quiz&lt;/b&gt; 1', $html);   // teacher-entered text is escaped
        $this->assertStringNotContainsString('<b>Quiz</b>', $html);
        $this->assertStringContainsString('Sep 15 – 19, 2025', $html);
        $this->assertStringContainsString('Hello, Alice!', $html);
        $this->assertStringNotContainsString('max_score', $html);
        $this->assertSame(2, $alice->counts['total']);

        // Carl has no address so no mail, but the schedule service still knows his one assessment
        $schedules = app(WatStudentScheduleService::class)->forReview($this->review());
        $this->assertSame(1, $schedules[$this->carl]['counts']['total']);
        $this->assertSame(2, $schedules[$this->alice]['counts']['total']);
        $this->assertFalse($schedules->has($this->bob));
        $this->assertFalse($schedules->has($this->dina));   // enrolled elsewhere
    }

    public function test_the_cid_chief_is_told_how_many_students_were_emailed(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->approveThroughTheChain();

        $bells = $this->bellText($this->cid);
        $this->assertStringContainsString('Emailed 1 student.', $bells);
        $this->assertStringContainsString('1 without an email address', $bells);
    }

    public function test_a_duplicate_dispatch_never_mails_the_section_twice(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $review = $this->approveThroughTheChain();

        NotifyWatApprovedStudentsJob::dispatch($review->id, (int) $review->cycle);
        NotifyWatApprovedStudentsJob::dispatch($review->id, (int) $review->cycle);

        Mail::assertSent(WatStudentScheduleMail::class, 1);
    }

    public function test_a_week_returned_before_approval_is_mailed_once_when_finally_approved(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->coordinatorSigns();
        $review = $this->review();
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        // the CID Chief sends it back instead of approving: nothing goes to students yet
        app(WatReviewService::class)->returnReview($review->fresh(), $this->cid, 'Please move the quiz.');
        Mail::assertNotSent(WatStudentScheduleMail::class);

        $this->approveThroughTheChain();

        $this->assertCount(1, $this->mailsFor('alice@crc.pshs.edu.ph'));
        $this->assertSame(2, (int) $this->review()->students_notified_cycle);
    }

    public function test_approval_on_the_monday_itself_still_emails_students(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->coordinatorSigns();
        $review = $this->review();
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        Carbon::setTestNow('2025-09-15 16:30:00');   // Monday of the week, late afternoon
        $this->actingAs($this->cid)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        Mail::assertSent(WatStudentScheduleMail::class, 1);
    }

    public function test_approval_after_the_monday_does_not_email_students_and_tells_the_cid_chief(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-17']])->assertOk();
        $this->coordinatorSigns();
        $review = $this->review();
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        Carbon::setTestNow('2025-09-16 08:00:00');   // Tuesday of the week
        $this->actingAs($this->cid)->post("/inbox/wat_reviews/{$review->id}/approve")->assertRedirect();

        Mail::assertNotSent(WatStudentScheduleMail::class);
        $this->assertNull($this->review()->students_notified_cycle);
        $this->assertSame(WatReview::STATUS_APPROVED, $this->review()->status);
        $this->assertStringContainsString('Approved after Monday', $this->bellText($this->cid));
    }

    public function test_a_week_with_nothing_plotted_sends_no_student_email(): void
    {
        $review = $this->review_without_items();

        $this->assertTrue($review->exists);
        $this->assertCount(0, app(WatStudentScheduleService::class)->forReview($review));
        Mail::assertNotSent(WatStudentScheduleMail::class);
    }

    public function test_week_range_and_time_labels_read_naturally(): void
    {
        $this->assertSame('Oct 26 – 30, 2026', WatStudentScheduleService::weekRangeLabel('2026-10-26'));
        $this->assertSame('Sep 28 – Oct 2, 2026', WatStudentScheduleService::weekRangeLabel('2026-09-30'));
        $this->assertSame('Dec 29, 2025 – Jan 2, 2026', WatStudentScheduleService::weekRangeLabel('2025-12-29'));
        $this->assertSame('7:30 – 8:30 AM', WatStudentScheduleService::timeLabel('07:30:00–08:30:00'));
        $this->assertSame('11:30 AM – 1:00 PM', WatStudentScheduleService::timeLabel('11:30–13:00'));
        $this->assertNull(WatStudentScheduleService::timeLabel(null));
    }

    /** An approved review row for a week that has no plotted assessments. */
    private function review_without_items(): WatReview
    {
        return app(WatReviewService::class)->ensure($this->section->id, $this->sy->id, self::W);
    }

    // ── push + portal link (students' own view of the approved week) ─────────

    /** @return \ArrayObject<int, array> every push the job sends: [studentId, title, body, data] */
    private function capturePushes(?int $failFor = null): \ArrayObject
    {
        $sent = new \ArrayObject();
        $this->mock(StudentPushService::class, function ($m) use ($sent, $failFor) {
            $m->shouldReceive('send')->andReturnUsing(function (int $id, string $title, string $body, array $data = []) use ($sent, $failFor) {
                if ($failFor === $id) {
                    throw new \RuntimeException('fcm down');
                }
                $sent[] = [$id, $title, $body, $data];

                return true;
            });
        });

        return $sent;
    }

    public function test_approval_pushes_each_student_who_has_assessments_even_without_an_email(): void
    {
        $sent = $this->capturePushes();
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();

        $this->approveThroughTheChain();

        $ids = collect($sent)->pluck(0)->sort()->values()->all();
        $this->assertSame(collect([$this->alice, $this->carl])->sort()->values()->all(), $ids);   // carl has no email address
        $first = collect($sent)->firstWhere(0, $this->alice);
        $this->assertSame('Your assessments are ready', $first[1]);
        $this->assertStringContainsString('1 assessment', $first[2]);
        $this->assertSame('wat_week_approved', $first[3]['type']);
        $this->assertSame($this->review()->id, $first[3]['wat_review_id']);
        $this->assertSame(self::W, $first[3]['week']);
        $this->assertCount(0, $this->mailsFor('bob@crc.pshs.edu.ph'));   // nobody pushes bob either
    }

    public function test_a_failing_push_does_not_stop_the_rest_or_the_email(): void
    {
        $sent = $this->capturePushes(failFor: $this->alice);
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();

        $this->approveThroughTheChain();

        $this->assertSame([$this->carl], collect($sent)->pluck(0)->all());
        $this->assertCount(1, $this->mailsFor('alice@crc.pshs.edu.ph'));
    }

    public function test_the_email_links_to_the_students_assessments_page_for_that_week(): void
    {
        $this->capturePushes();
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->approveThroughTheChain();

        $html = $this->mailsFor('alice@crc.pshs.edu.ph')->first()->render();

        $this->assertStringContainsString(route('student-portal.assessments', ['week' => self::W]), $html);
        $this->assertStringContainsString('Open in Student Portal', $html);
    }

    public function test_no_push_when_approval_is_after_monday_or_for_an_amended_week(): void
    {
        $sent = $this->capturePushes();
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        Carbon::setTestNow('2025-09-16 10:00:00');   // Tuesday of the week: too late for a "here is your week" notice

        $this->approveThroughTheChain();

        $this->assertCount(0, $sent);
    }
}
