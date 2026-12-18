<?php

namespace Tests\Feature\StudentPortal;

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
class AssessmentControllerTest extends TestCase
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

    private function signIn(int $studentId): void
    {
        DB::table('students')->where('id', $studentId)->update(['pisaysystemID' => 'PS'.$studentId]);
        session(['student_pisaysystemID' => 'PS'.$studentId]);
    }

    private function plotAndApprove(): void
    {
        $this->plot($this->teacher, $this->record, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();
        $this->approveThroughTheChain();
    }

    public function test_requires_a_student_portal_session(): void
    {
        $this->get(route('student-portal.assessments'))->assertRedirect(route('student-portal.login'));
    }

    public function test_student_sees_only_their_own_approved_week(): void
    {
        $this->plotAndApprove();
        $this->signIn($this->alice);

        $this->get(route('student-portal.assessments', ['week' => self::W]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('StudentPortal/Assessments')
                ->where('week.state', 'approved')
                ->where('week.counts.total', 1)
                ->where('week.week.start', self::W)
                ->where('week.days.1.items.0.title', 'Quiz 1'));

        $this->signIn($this->bob);
        $this->get(route('student-portal.assessments', ['week' => self::W]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('week.counts.total', 0));
    }

    public function test_default_week_is_this_week_and_may_be_not_approved(): void
    {
        $this->plotAndApprove();
        $this->signIn($this->alice);

        $this->get(route('student-portal.assessments'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('week.week.start', '2025-09-08')->where('week.state', 'not_approved'));
    }

    public function test_a_week_out_of_range_is_404(): void
    {
        $this->signIn($this->alice);

        $this->get(route('student-portal.assessments', ['week' => '2025-12-01']))->assertNotFound();
        $this->get(route('student-portal.assessments', ['week' => 'nope']))->assertNotFound();
    }

    public function test_page_props_carry_no_scores(): void
    {
        $this->plotAndApprove();
        $this->signIn($this->alice);

        $json = $this->get(route('student-portal.assessments', ['week' => self::W]))->getContent();

        $this->assertStringNotContainsString('max_score', $json);
    }
}
