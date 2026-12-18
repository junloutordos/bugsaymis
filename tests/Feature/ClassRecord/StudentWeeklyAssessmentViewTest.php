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
use App\Services\ClassRecord\StudentWeeklyAssessmentView;
use App\Services\ClassRecord\WatStudentScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * (fixtures copied from WatStudentScheduleEmailTest) What a student sees of their approved week.
 *
 * Original note: when the CID Chief approves a section's Weekly Assessment Tracker, each student of that section is
 * emailed their own schedule for the week — students only, email only, and only when the approval
 * lands on or before the Monday of that week.
 *
 * Calendar: W = week of Mon 2025-09-15; "now" is Tue 2025-09-09 unless a test moves it.
 */
class StudentWeeklyAssessmentViewTest extends TestCase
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

    private function payload(int $studentId, ?string $week = self::W): array
    {
        return app(StudentWeeklyAssessmentView::class)->forStudent($studentId, $week);
    }

    private function itemTitles(array $payload): array
    {
        return collect($payload['days'])->flatMap(fn ($d) => collect($d['items'])->pluck('title'))->all();
    }

    private function plotAndApprove(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->approveThroughTheChain();
    }

    public function test_approved_week_shows_the_students_own_items_and_counts(): void
    {
        $this->plotAndApprove();

        $p = $this->payload($this->alice);

        $this->assertSame(StudentWeeklyAssessmentView::STATE_APPROVED, $p['state']);
        $this->assertSame(['Quiz 1'], $this->itemTitles($p));
        $this->assertSame(1, $p['counts']['total']);
        $this->assertCount(5, $p['days']);
        $this->assertSame('2025-09-15', $p['week']['start']);
        $this->assertNotNull($p['approved_at']);
    }

    public function test_a_student_not_on_the_roster_sees_no_items(): void
    {
        $this->plotAndApprove();

        $p = $this->payload($this->bob);

        $this->assertSame([], $this->itemTitles($p));
        $this->assertSame(0, $p['counts']['total']);
    }

    public function test_a_student_of_another_section_gets_not_approved_and_nothing(): void
    {
        $this->plotAndApprove();

        $p = $this->payload($this->dina);

        $this->assertSame(StudentWeeklyAssessmentView::STATE_NOT_APPROVED, $p['state']);
        $this->assertSame([], $this->itemTitles($p));
    }

    public function test_a_class_only_some_students_sit_in_reaches_only_them(): void
    {
        $this->plotAndApprove();
        $electiveTeacher = User::factory()->create(['name' => 'Mr. Tan']);
        $elective = $this->makeRecord($electiveTeacher, $this->section);
        $this->rosterIn($this->makeQuarter($elective, 1), $this->alice, 1);

        // plotted after approval is not part of what we test; re-plot before a fresh approval instead
        WatReview::query()->delete();
        $this->plot($electiveTeacher, $elective, [['title' => 'Lab Report', 'date' => '2025-09-17']])->assertOk();
        $this->approveThroughTheChain();

        $this->assertContains('Lab Report', $this->itemTitles($this->payload($this->alice)));
        $this->assertNotContains('Lab Report', $this->itemTitles($this->payload($this->carl)));
    }

    public function test_pending_update_and_amended_reviews_still_show_with_a_notice_state(): void
    {
        $this->plotAndApprove();

        WatReview::whereKey($this->review()->id)->update(['revision_pending_at' => now()]);
        $p = $this->payload($this->alice);
        $this->assertSame(StudentWeeklyAssessmentView::STATE_PENDING_UPDATE, $p['state']);
        $this->assertSame(['Quiz 1'], $this->itemTitles($p));

        WatReview::whereKey($this->review()->id)->update(['revision_pending_at' => null, 'status' => WatReview::STATUS_AMENDED]);
        $this->assertSame(StudentWeeklyAssessmentView::STATE_PENDING_UPDATE, $this->payload($this->alice)['state']);
    }

    public function test_a_week_not_yet_approved_is_not_approved_and_hides_items(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->assertSame(StudentWeeklyAssessmentView::STATE_NOT_APPROVED, $this->payload($this->alice)['state']);

        $this->coordinatorSigns();   // coordinator_reviewed only
        $p = $this->payload($this->alice);
        $this->assertSame(StudentWeeklyAssessmentView::STATE_NOT_APPROVED, $p['state']);
        $this->assertSame([], $this->itemTitles($p));
    }

    public function test_a_late_approval_after_monday_is_still_visible(): void
    {
        $this->plotAndApprove();
        WatReview::whereKey($this->review()->id)->update(['cid_at' => '2025-09-17 09:00:00']);

        $this->assertSame(StudentWeeklyAssessmentView::STATE_APPROVED, $this->payload($this->alice)['state']);
    }

    public function test_weeks_outside_the_allowed_range_are_refused(): void
    {
        $this->plotAndApprove();

        foreach (['2025-09-29', '2025-09-01', 'not-a-date'] as $bad) {
            try {
                $this->payload($this->alice, $bad);
                $this->fail("week {$bad} should be refused");
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_default_week_is_this_week_and_neighbours_are_bounded(): void
    {
        $this->plotAndApprove();

        $now = $this->payload($this->alice, null);
        $this->assertSame('2025-09-08', $now['week']['start']);
        $this->assertSame('2025-09-15', $now['next']);   // the coming week is reachable
        $this->assertNull($now['prev']);

        $coming = $this->payload($this->alice, self::W);
        $this->assertSame('2025-09-08', $coming['prev']);
        $this->assertNull($coming['next']);
    }

    public function test_a_student_with_no_current_enrollment_gets_not_approved(): void
    {
        $nobody = $this->student('Dela Cruz', 'EVA', 'eva@crc.pshs.edu.ph');

        $this->assertSame(StudentWeeklyAssessmentView::STATE_NOT_APPROVED, $this->payload($nobody)['state']);
    }

    public function test_for_student_matches_the_email_builder_and_leaks_no_scores(): void
    {
        $this->plotAndApprove();

        $fromEmail = app(WatStudentScheduleService::class)->forReview($this->review())[$this->alice];
        $fromStudent = app(WatStudentScheduleService::class)->forStudent($this->review(), $this->alice);

        $this->assertSame($fromEmail['days'], $fromStudent['days']);
        $this->assertSame($fromEmail['counts'], $fromStudent['counts']);

        $json = json_encode($this->payload($this->alice));
        foreach (['max_score', 'score', 'compliance'] as $word) {
            $this->assertStringNotContainsString($word, $json);
        }
    }
}
