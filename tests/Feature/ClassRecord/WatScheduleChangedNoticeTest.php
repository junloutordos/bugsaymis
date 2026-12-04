<?php

namespace Tests\Feature\ClassRecord;

use App\Jobs\NotifyWatApprovedStudentsJob;
use App\Jobs\NotifyWatScheduleChangedStudentsJob;
use App\Mail\ClassRecord\WatStudentScheduleChangedMail;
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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * A week students were already told about is locked to teachers, so the only way to re-date it on the Setup tab
 * is the Administrator bypass. Students then hear exactly what moved — once, only about their own
 * assessments, whatever the Monday cutoff of the first schedule email.
 *
 * Calendar: W = week of Mon 2025-09-15; "now" is Tue 2025-09-09 unless a test moves it.
 */
class WatScheduleChangedNoticeTest extends TestCase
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
            'id' => \App\Models\ClassRecord\ClassRecordAssessment::whereHas('quarter', fn ($q) => $q->where('class_record_id', $record->id))->where('title', $r['title'])->value('id'),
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
        return Mail::sent(WatStudentScheduleChangedMail::class, fn ($m) => $m->hasTo($address));
    }

    // ── tests ─────────────────────────────────────────────────────────────────

    /** Approved and mailed on Tue Sep 9 (before the Monday): students hold a schedule on record. */
    private function approveAndNotify(array $rows): WatReview
    {
        $this->plot($this->teacher, $this->record, $rows)->assertOk();
        $review = $this->approveThroughTheChain();
        Mail::assertSent(WatStudentScheduleMail::class, 1);
        $this->assertNotNull($review->students_schedule_snapshot);

        return $review;
    }

    private function runNotice(int $reviewId): void
    {
        app()->call([new NotifyWatScheduleChangedStudentsJob($reviewId), 'handle']);
    }

    public function test_an_administrator_moving_a_date_in_a_notified_week_tells_the_affected_students(): void
    {
        $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        $this->plot($this->superAdmin(), $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-18']])->assertOk();

        $mails = $this->mailsFor('alice@crc.pshs.edu.ph');
        $this->assertCount(1, $mails);
        $change = $mails->first()->changes[0];
        $this->assertSame('moved', $change['kind']);
        $this->assertSame('Tue, Sep 16', $change['from']);
        $this->assertSame('Thu, Sep 18', $change['to']);
        $this->assertCount(0, $this->mailsFor('bob@crc.pshs.edu.ph'));
        $this->assertCount(0, $this->mailsFor('dina@crc.pshs.edu.ph'));
        Mail::assertSent(WatStudentScheduleMail::class, 1);   // the whole week is not mailed again
        $this->assertStringContainsString('Notified 2 students', $this->bellText($this->cid));
    }

    public function test_the_notice_ignores_the_monday_cutoff(): void
    {
        $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-17']]);
        Carbon::setTestNow('2025-09-16 08:00:00');   // Tuesday of the week
        // once the week has started even an Administrator cannot drop a date, but can still add one
        $this->plot($this->superAdmin(), $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-17'], ['title' => 'Quiz 2', 'date' => '2025-09-19']])->assertOk();

        $mails = $this->mailsFor('alice@crc.pshs.edu.ph');
        $this->assertCount(1, $mails);
        $this->assertSame('added', $mails->first()->changes[0]['kind']);
        $this->assertSame('Quiz 2', $mails->first()->changes[0]['title']);
    }

    public function test_a_teacher_cannot_move_the_date_and_nobody_is_notified(): void
    {
        $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-18']])->assertStatus(422);

        Mail::assertNotSent(WatStudentScheduleChangedMail::class);
    }

    public function test_a_save_that_changes_no_date_sends_nothing(): void
    {
        $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        $this->plot($this->superAdmin(), $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();

        Mail::assertNotSent(WatStudentScheduleChangedMail::class);
    }

    public function test_saves_are_compared_once_after_the_delay_so_a_reverted_move_announces_nothing(): void
    {
        $review = $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        Queue::fake();
        $admin = $this->superAdmin();
        $this->plot($admin, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-18']])->assertOk();
        $this->plot($admin, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();

        Queue::assertPushed(NotifyWatScheduleChangedStudentsJob::class, 2);
        Queue::assertPushed(NotifyWatScheduleChangedStudentsJob::class, fn ($job) => $job->delay !== null);

        $this->runNotice($review->id);
        $this->runNotice($review->id);
        Mail::assertNotSent(WatStudentScheduleChangedMail::class);
    }

    public function test_a_duplicate_run_never_notifies_twice(): void
    {
        $review = $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        Queue::fake();
        $this->plot($this->superAdmin(), $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-18']])->assertOk();

        $this->runNotice($review->id);
        $this->runNotice($review->id);

        $this->assertCount(1, $this->mailsFor('alice@crc.pshs.edu.ph'));
    }

    public function test_a_week_mailed_before_snapshots_existed_queues_nothing(): void
    {
        $review = $this->approveAndNotify([['title' => 'Quiz 1', 'date' => '2025-09-16']]);
        WatReview::whereKey($review->id)->update(['students_schedule_snapshot' => null]);
        Queue::fake();
        $this->plot($this->superAdmin(), $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-18']])->assertOk();

        Queue::assertNotPushed(NotifyWatScheduleChangedStudentsJob::class);
    }

    public function test_each_student_is_told_only_about_assessments_they_sit_in_and_text_is_escaped(): void
    {
        $electiveTeacher = User::factory()->create(['name' => 'Mr. Tan']);
        $elective = $this->makeRecord($electiveTeacher, $this->section);
        $electiveQuarter = $this->makeQuarter($elective, 1);
        $this->rosterIn($electiveQuarter, $this->alice, 1);

        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->plot($electiveTeacher, $elective, [['title' => '<b>Lab</b> Report', 'date' => '2025-09-17']])->assertOk();
        $this->approveThroughTheChain();

        // only the elective (Alice alone) moves
        $this->plot($this->superAdmin(), $elective, [['title' => '<b>Lab</b> Report', 'date' => '2025-09-18']])->assertOk();

        $alice = $this->mailsFor('alice@crc.pshs.edu.ph');
        $this->assertCount(1, $alice);
        $this->assertCount(1, $alice->first()->changes);
        $html = $alice->first()->render();
        $this->assertStringContainsString('&lt;b&gt;Lab&lt;/b&gt; Report', $html);
        $this->assertStringNotContainsString('<b>Lab</b>', $html);
        $this->assertStringNotContainsString('Quiz 1', $html);
        $this->assertStringContainsString('Hello, Alice!', $html);
    }
}
