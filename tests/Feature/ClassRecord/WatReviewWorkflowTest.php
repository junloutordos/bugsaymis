<?php

namespace Tests\Feature\ClassRecord;

use App\Mail\ClassRecord\WatNoticeMail;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\WatReview;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\ClassRecord\WatLockService;
use App\Services\DigitalSignatureService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * Weekly Assessment Tracker review chain: Homeroom Coordinator → ACIDAA → CID Chief (e-signed),
 * teacher edit-lock, coordinator-opened revision window, Approvals Inbox wiring and reminders.
 *
 * Calendar used throughout: W = week of Mon 2025-09-15 (plotting deadline Wed 09-10 12:00,
 * coordinator deadline Thu 09-11 17:00, ACIDAA deadline Fri 09-12 12:00); W2 = week of Mon 2025-09-22.
 */
class WatReviewWorkflowTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use \Tests\Feature\Delegation\Concerns\DelegationFixtures;
    use RefreshDatabase;

    private const W = '2025-09-15';
    private const W2 = '2025-09-22';

    private Section $section;
    private User $teacher;
    private User $coordinator;
    private User $acidaa;
    private User $cid;
    private ClassRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        Carbon::setTestNow('2025-09-09 10:00:00');   // Tuesday, before W's Wednesday deadline

        $this->section = $this->makeSection();
        $this->teacher = User::factory()->create();
        $this->record = $this->makeRecord($this->teacher, $this->section);
        $this->makeQuarter($this->record, 1);
        $this->coordinator = $this->makeCoordinator($this->section);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** @param  array<int, array{title: string, date: string, id?: int}>  $rows */
    private function save(User $user, array $rows, ?ClassRecord $record = null)
    {
        $record ??= $this->record;
        $payload = collect($rows)->values()->map(fn ($r, $i) => array_filter([
            'id' => $r['id'] ?? null,
            'grading_category_id' => $this->category->id,
            'assessment_number' => $i + 1,
            'title' => $r['title'],
            'is_graded' => true,
            'activity_date' => $r['date'],
            'max_score' => 20,
        ], fn ($v) => $v !== null))->all();

        return $this->actingAs($user)->postJson("/api/v1/class-records/{$record->id}/quarters/1/assessments", ['assessments' => $payload]);
    }

    /** Plots "Quiz 1" in W and returns its id. */
    private function plotQuizInW(): int
    {
        $this->save($this->teacher, [['title' => 'Quiz 1', 'date' => '2025-09-16']])->assertOk();

        return (int) ClassRecordAssessment::where('title', 'Quiz 1')->value('id');
    }

    private function coordinatorSigns(?string $pin = null)
    {
        return $this->actingAs($this->coordinator)->post('/class-records/wat/coordinator-review', array_filter([
            'section_id' => $this->section->id, 'week_start' => self::W, 'pin' => $pin,
        ]));
    }

    private function review(): WatReview
    {
        return WatReview::where('section_id', $this->section->id)->where('week_start', self::W)->firstOrFail();
    }

    private function inboxApprove(User $user, WatReview $review, ?string $pin = null)
    {
        return $this->actingAs($user)->post("/inbox/wat_reviews/{$review->id}/approve", array_filter(['pin' => $pin]));
    }

    // ── coordinator comment → revision window ─────────────────────────────────

    public function test_only_the_resolved_coordinator_can_comment_or_sign(): void
    {
        $this->plotQuizInW();
        $other = User::factory()->create();

        $this->actingAs($other)->post('/class-records/wat/comment', ['section_id' => $this->section->id, 'week_start' => self::W, 'body' => 'x'])->assertForbidden();
        $this->actingAs($this->teacher)->post('/class-records/wat/coordinator-review', ['section_id' => $this->section->id, 'week_start' => self::W])->assertForbidden();
        $this->assertDatabaseCount('wat_reviews', 0);
    }

    public function test_after_the_wednesday_deadline_only_a_coordinator_comment_reopens_the_week_for_teachers(): void
    {
        $quizId = $this->plotQuizInW();
        Carbon::setTestNow('2025-09-11 10:00:00');   // Thursday: W's plotting deadline has passed

        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16'], ['title' => 'Quiz 2', 'date' => '2025-09-17']])
            ->assertStatus(422);

        $this->actingAs($this->coordinator)->post('/class-records/wat/comment', [
            'section_id' => $this->section->id, 'week_start' => self::W, 'body' => 'Please add a second quiz midweek.',
        ])->assertRedirect();

        $this->assertSame(WatReview::STATUS_IN_REVIEW, $this->review()->status);
        $this->assertTrue(app(WatLockService::class)->revisionWindowOpen($this->section->id, $this->sy->id, self::W));

        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16'], ['title' => 'Quiz 2', 'date' => '2025-09-17']])
            ->assertOk();
        // the teacher was told, by bell and email
        $this->assertCount(1, $this->teacher->fresh()->notifications);
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->teacher));
    }

    public function test_the_deadline_is_still_enforced_for_other_weeks_while_one_week_is_open_for_revision(): void
    {
        $this->plotQuizInW();
        Carbon::setTestNow('2025-09-19 10:00:00');   // Friday: W2's deadline (Wed 09-17) passed too
        $this->actingAs($this->coordinator)->post('/class-records/wat/comment', [
            'section_id' => $this->section->id, 'week_start' => self::W, 'body' => 'Revise W only.',
        ]);

        $this->save($this->teacher, [['title' => 'Quiz 1', 'date' => '2025-09-23']])->assertStatus(422);
    }

    // ── coordinator signs → teachers locked ───────────────────────────────────

    public function test_coordinator_review_signs_locks_the_week_and_hands_off_to_acidaa(): void
    {
        $this->plotQuizInW();

        $this->coordinatorSigns()->assertRedirect();

        $review = $this->review();
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $review->status);
        $this->assertSame($this->coordinator->id, (int) $review->coordinator_by_id);
        $this->assertNotNull($review->content_hash);
        $this->assertDatabaseHas('digital_signatures', [
            'signable_type' => WatReview::class, 'signable_id' => $review->id, 'signer_id' => $this->coordinator->id,
        ]);
        $this->assertCount(1, $this->acidaa->fresh()->notifications);   // hand-off
        $this->assertCount(1, $this->teacher->fresh()->notifications);  // "locked" notice
    }

    public function test_a_signed_week_rejects_every_teacher_write_path(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();

        // add / re-date / edit / remove through the Setup save
        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16'], ['title' => 'Quiz 2', 'date' => '2025-09-17']])->assertStatus(422)->assertJsonFragment(['message' => app(WatLockService::class)->lockedMessage($this->section->id, $this->sy->id, ['2025-09-17'], $this->teacher)]);
        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => self::W2]])->assertStatus(422);
        // (a pure title / max-score correction is allowed — see the post-review correction tests below)
        $this->save($this->teacher, [['title' => 'Unrelated', 'date' => '2025-09-24']])->assertStatus(422);   // would delete Quiz 1

        // calendar "plot" endpoint
        $this->actingAs($this->teacher)->postJson("/api/v1/class-records/{$this->record->id}/quarters/1/assessments/plot", [
            'grading_category_id' => $this->category->id, 'title' => 'Quiz 3', 'activity_date' => '2025-09-18', 'max_score' => 10,
        ])->assertStatus(422);

        // deletion request
        $this->actingAs($this->teacher)->postJson("/api/v1/class-records/{$this->record->id}/quarters/1/assessments/{$quizId}/request-deletion", ['reason' => 'oops'])->assertStatus(422);

        $this->assertSame('Quiz 1', ClassRecordAssessment::findOrFail($quizId)->title);
    }

    public function test_untouched_rows_in_a_locked_week_do_not_block_saving_other_weeks(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();

        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16'], ['title' => 'Later quiz', 'date' => '2025-09-24']])->assertOk();
    }

    public function test_ila_dates_in_a_signed_week_cannot_be_added_or_removed(): void
    {
        $subject = $this->makeSubject();
        $subject->update(['has_ilp' => true]);
        $ilaRecord = $this->makeRecord($this->teacher, $this->section, $subject);
        $this->makeQuarter($ilaRecord, 1);
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $this->actingAs($this->teacher)->postJson("/api/v1/class-records/{$ilaRecord->id}/quarters/1/ila/dates", ['date' => '2025-09-17'])->assertStatus(422);
    }

    public function test_archiving_a_record_with_plotted_work_in_a_signed_week_is_blocked(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $this->actingAs($this->teacher)->deleteJson("/api/v1/class-records/{$this->record->id}", ['pin' => '123456'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'locked'));
    }

    public function test_a_science_core_record_is_locked_when_any_homeroom_at_its_grade_signs_the_week(): void
    {
        $sci = Section::create(['levelid' => 8, 'sectionname' => 'SCI-8-Chem', 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
        $sciTeacher = User::factory()->create();
        $sciRecord = $this->makeRecord($sciTeacher, $sci);
        $this->makeQuarter($sciRecord, 1);
        $this->save($sciTeacher, [['title' => 'Lab 1', 'date' => '2025-09-17']], $sciRecord)->assertOk();

        $this->coordinatorSigns();

        $this->save($sciTeacher, [['title' => 'Lab 2', 'date' => '2025-09-18']], $sciRecord)->assertStatus(422);
    }

    public function test_only_the_administrator_role_can_edit_a_locked_week(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        // class-records.admin (what the CID Chief holds) is NOT enough...
        $classRecordAdmin = $this->adminUser();
        $this->assertNotNull(app(WatLockService::class)->lockedMessage($this->section->id, $this->sy->id, [self::W], $classRecordAdmin));
        // ...the Administrator role is.
        $this->assertNull(app(WatLockService::class)->lockedMessage($this->section->id, $this->sy->id, [self::W], $this->superAdmin()));
    }

    // ── ACIDAA → CID Chief via the Approvals Inbox ────────────────────────────

    public function test_acidaa_then_cid_chief_sign_through_the_inbox_and_every_stage_leaves_a_signature(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();
        $review = $this->review();

        // each stage is for its own person only
        $this->inboxApprove($this->cid, $review)->assertForbidden();
        $this->inboxApprove($this->teacher, $review)->assertForbidden();

        $this->inboxApprove($this->acidaa, $review)->assertRedirect();
        $this->assertSame(WatReview::STATUS_ACIDAA_REVIEWED, $review->fresh()->status);
        $this->assertCount(1, $this->cid->fresh()->notifications);

        $this->inboxApprove($this->acidaa, $review)->assertStatus(403);   // not the CID stage's signer, and never twice
        $this->inboxApprove($this->cid, $review)->assertRedirect();

        $review = $review->fresh();
        $this->assertSame(WatReview::STATUS_APPROVED, $review->status);
        $stages = DigitalSignature::where('signable_type', WatReview::class)->where('signable_id', $review->id)
            ->get()->map(fn ($s) => $s->metadata['stage'])->sort()->values()->all();
        $this->assertSame([WatReview::STAGE_ACIDAA, WatReview::STAGE_CID, WatReview::STAGE_COORDINATOR], $stages);
        $this->assertTrue($review->isLocked());

        // a finished item answers 409, never a second signature
        $this->inboxApprove($this->cid, $review)->assertStatus(409);
    }

    public function test_cid_chief_cannot_skip_the_acidaa_stage_even_with_class_records_admin(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();
        $seeded = $this->seededCidChief();

        $this->inboxApprove($seeded, $this->review())->assertForbidden();
    }

    public function test_the_inbox_lists_a_signed_week_for_acidaa_then_for_the_cid_chief(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $tabs = (new ApprovalInboxService($this->acidaa))->getPendingItems();
        $tab = collect($tabs)->firstWhere('type', 'wat_reviews');
        $this->assertSame(1, $tab['count']);
        $this->assertSame('acidaa', $tab['items'][0]['wat']['stage']);
        $this->assertNull(collect((new ApprovalInboxService($this->cid))->getPendingItems())->firstWhere('type', 'wat_reviews'));

        $this->inboxApprove($this->acidaa, $this->review());
        $this->assertNull(collect((new ApprovalInboxService($this->acidaa))->getPendingItems())->firstWhere('type', 'wat_reviews'));
        $this->assertSame('cid', collect((new ApprovalInboxService($this->cid))->getPendingItems())->firstWhere('type', 'wat_reviews')['items'][0]['wat']['stage']);
    }

    public function test_signature_pin_is_required_and_checked_before_any_state_change(): void
    {
        $this->plotQuizInW();
        app(DigitalSignatureService::class)->setPin($this->coordinator, '123456');

        $this->coordinatorSigns('000000')->assertSessionHasErrors('pin');
        $this->assertDatabaseCount('wat_reviews', 0);   // nothing created, nothing signed
        $this->assertSame(0, DigitalSignature::count());

        $this->coordinatorSigns('123456')->assertSessionHasNoErrors();
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $this->review()->status);
    }

    // ── Return for revision ───────────────────────────────────────────────────

    public function test_delegates_cover_the_acidaa_and_cid_chief_stages_signing_as_themselves(): void
    {
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['wat_reviews']]);
        $acidaaDelegate = $this->emp();
        $cidDelegate = $this->emp();
        foreach ([[$this->acidaa, $acidaaDelegate], [$this->cid, $cidDelegate]] as [$delegator, $delegate]) {
            $r = $this->acceptedRequest($delegator, $delegate, ['starts' => now()->toDateString()]);
            app(\App\Services\Delegation\DelegationRequestService::class)->approve($this->admin(), $r, null);
        }
        $this->plotQuizInW();
        $this->coordinatorSigns();
        $review = $this->review();

        $this->inboxApprove($cidDelegate, $review)->assertForbidden();   // not at the CID stage yet
        $this->inboxApprove($acidaaDelegate, $review)->assertRedirect();
        $this->assertSame($acidaaDelegate->id, (int) $review->fresh()->acidaa_by_id);

        $this->inboxApprove($acidaaDelegate, $review)->assertForbidden();
        $this->inboxApprove($cidDelegate, $review)->assertRedirect();
        $this->assertSame(WatReview::STATUS_APPROVED, $review->fresh()->status);
        $this->assertSame($cidDelegate->id, (int) $review->fresh()->cid_by_id);
        $this->assertSame(2, \App\Models\DelegationAction::count());
    }

    public function test_acidaa_can_return_a_week_which_unlocks_teachers_and_restarts_the_chain(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();
        $review = $this->review();

        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/decline", [])->assertSessionHasErrors('reason');
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/decline", ['reason' => 'Two majors on one day.'])->assertRedirect();

        $review = $review->fresh();
        $this->assertSame(WatReview::STATUS_IN_REVIEW, $review->status);
        $this->assertSame(2, (int) $review->cycle);
        $this->assertNull($review->coordinator_at);
        $this->assertFalse($review->isLocked());
        $this->assertDatabaseHas('wat_review_comments', ['wat_review_id' => $review->id, 'kind' => 'return', 'cycle' => 1]);

        // teachers can edit again, even past the Wednesday cutoff
        Carbon::setTestNow('2025-09-11 09:00:00');
        $this->save($this->teacher, [['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-17']])->assertOk();

        // the coordinator must sign afresh; only the new cycle's signature counts on the printed form
        $this->coordinatorSigns()->assertRedirect();
        $this->assertSame(2, DigitalSignature::where('signable_type', WatReview::class)->count());
        $this->assertSame(1, count(app(\App\Services\ClassRecord\WatReviewService::class)->signaturesFor($this->review())));
    }

    public function test_later_stages_refuse_when_the_plotted_week_changed_after_the_coordinator_signed(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();
        // an Administrator edits the locked week afterwards
        ClassRecordAssessment::where('title', 'Quiz 1')->update(['title' => 'Quiz 1 (edited)']);

        $this->inboxApprove($this->acidaa, $this->review())->assertStatus(409);
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $this->review()->status);
    }

    // ── Bulk approve ──────────────────────────────────────────────────────────

    public function test_bulk_approve_signs_every_item_with_one_pin_and_reports_what_it_skipped(): void
    {
        // three sections, each with its own coordinator signing the same week
        $reviews = [];
        $sections = [$this->section, $this->makeSection(), $this->makeSection()];
        foreach ($sections as $i => $section) {
            $teacher = $i === 0 ? $this->teacher : User::factory()->create();
            $record = $i === 0 ? $this->record : $this->makeRecord($teacher, $section);
            if ($i !== 0) {
                $this->makeQuarter($record, 1);
            }
            $this->save($teacher, [['title' => "Quiz {$i}", 'date' => '2025-09-16']], $record)->assertOk();
            $coordinator = $i === 0 ? $this->coordinator : $this->makeCoordinator($section);
            $this->actingAs($coordinator)->post('/class-records/wat/coordinator-review', ['section_id' => $section->id, 'week_start' => self::W])->assertRedirect();
            $reviews[] = WatReview::where('section_id', $section->id)->firstOrFail();
        }
        // ...and one of them changed after signing, so it must be skipped
        ClassRecordAssessment::where('title', 'Quiz 2')->update(['title' => 'tampered']);

        app(DigitalSignatureService::class)->setPin($this->acidaa, '654321');
        $ids = collect($reviews)->pluck('id')->all();

        $this->actingAs($this->acidaa)->postJson('/inbox/wat-reviews/bulk-approve', ['ids' => $ids, 'pin' => '000000'])->assertStatus(422);
        $this->assertSame(0, WatReview::where('status', WatReview::STATUS_ACIDAA_REVIEWED)->count());

        $res = $this->actingAs($this->acidaa)->postJson('/inbox/wat-reviews/bulk-approve', ['ids' => $ids, 'pin' => '654321'])->assertOk();
        $this->assertCount(2, $res->json('approved'));
        $this->assertCount(1, $res->json('skipped'));
        $this->assertSame($reviews[2]->id, $res->json('skipped.0.id'));
        $this->assertSame(2, DigitalSignature::where('metadata->stage', WatReview::STAGE_ACIDAA)->count());   // one signature per item

        // the CID Chief bulk-approves the same way; a user with no stage on an item skips it
        $res = $this->actingAs($this->cid)->postJson('/inbox/wat-reviews/bulk-approve', ['ids' => $ids])->assertOk();
        $this->assertCount(2, $res->json('approved'));
        $this->assertSame(2, WatReview::where('status', WatReview::STATUS_APPROVED)->count());
    }

    public function test_coordinator_can_sign_all_their_sections_for_the_week_with_one_pin(): void
    {
        $second = $this->makeSection();
        $secondRecord = $this->makeRecord($this->teacher, $second);
        $this->makeQuarter($secondRecord, 1);
        $this->makeCoordinator($second, $this->coordinator);   // same person coordinates both
        $this->plotQuizInW();
        $this->save($this->teacher, [['title' => 'Quiz B', 'date' => '2025-09-17']], $secondRecord)->assertOk();

        $this->actingAs($this->coordinator)->post('/class-records/wat/coordinator-review-all', ['week_start' => self::W])->assertRedirect();

        $this->assertSame(2, WatReview::where('status', WatReview::STATUS_COORDINATOR_REVIEWED)->count());
        $this->assertSame(2, DigitalSignature::where('signer_id', $this->coordinator->id)->count());
    }

    // ── Page + PDF ────────────────────────────────────────────────────────────

    public function test_wat_page_exposes_the_workflow_to_coordinator_and_teacher(): void
    {
        $this->plotQuizInW();
        $this->actingAs($this->coordinator)->get('/class-records/wat?section='.$this->section->id.'&week='.self::W)
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('workflow.stage', 'coordinator')->where('workflow.can_sign', true)->where('workflow.locked', false)
                ->has('workflow.timeline', 3));

        $this->coordinatorSigns();
        // a plain subject teacher reaches the WAT (read-only) through a teaching load in the section
        $load = \App\Models\FacultyLoading\FacultyLoad::create([
            'user_id' => $this->teacher->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => \App\Models\FacultyLoading\AcademicTerm::where('school_year_id', $this->sy->id)->value('id'),
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $this->teacher->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $load->academic_term_id, 'assignment_type' => 'teaching',
            'subject_id' => $this->record->subject_id, 'section_id' => $this->section->id, 'load_units' => 3,
        ]);
        $this->actingAs($this->teacher)->get('/class-records/wat?section='.$this->section->id.'&week='.self::W)
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('workflow.locked', true)->where('workflow.can_sign', false)->where('workflow.stage', null));
    }

    public function test_review_all_sections_page_shows_each_sections_chain_status_and_who_can_sign(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $this->actingAs($this->acidaa)->get('/class-records/wat/review?week='.self::W)
            ->assertOk()->assertInertia(fn ($page) => $page
                ->where('summary.0.workflow.status', WatReview::STATUS_COORDINATOR_REVIEWED)
                ->where('summary.0.workflow.locked', true)
                ->where('summary.0.workflow.stage', 'acidaa'));
    }

    public function test_the_legacy_single_stage_review_endpoint_is_retired(): void
    {
        $this->actingAs($this->acidaa)->post('/class-records/wat/review', ['section_id' => $this->section->id, 'week_start' => self::W])
            ->assertStatus(410);
        $this->assertDatabaseCount('wat_reviews', 0);
    }

    public function test_class_record_page_tells_the_date_pickers_which_weeks_are_locked_or_open_for_revision(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $this->actingAs($this->teacher)->get("/class-records/{$this->record->id}")
            ->assertOk()->assertInertia(fn ($page) => $page->where('watWeeks.locked', [self::W]));
    }

    public function test_the_printed_wat_carries_the_coordinator_signature_stamp(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();

        $res = $this->actingAs($this->coordinator)->get('/class-records/wat/print?section='.$this->section->id.'&week='.self::W);
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $text = (new \Smalot\PdfParser\Parser)->parseContent($res->streamedContent())->getText();
        $this->assertStringContainsString('Digitally signed', $text);

        // before anyone signs there is no stamp
        WatReview::query()->delete();
        $res = $this->actingAs($this->coordinator)->get('/class-records/wat/print?section='.$this->section->id.'&week='.self::W);
        $this->assertStringNotContainsString('Digitally signed', (new \Smalot\PdfParser\Parser)->parseContent($res->streamedContent())->getText());
    }

    // ── Reminders ─────────────────────────────────────────────────────────────

    public function test_coordinator_and_teacher_get_a_bell_and_email_reminder_before_the_thursday_deadline(): void
    {
        $this->plotQuizInW();
        Carbon::setTestNow('2025-09-11 07:00:00');   // Thursday morning: W awaits the coordinator
        $this->actingAs($this->coordinator)->post('/class-records/wat/comment', ['section_id' => $this->section->id, 'week_start' => self::W, 'body' => 'Fix dates.']);
        $this->coordinator->notifications()->delete();
        $this->teacher->notifications()->delete();
        Mail::fake();

        $this->artisan('wat:send-review-reminders')->assertSuccessful();

        $this->assertCount(1, $this->coordinator->fresh()->notifications);
        $this->assertCount(1, $this->teacher->fresh()->notifications);
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->coordinator) && ! str_starts_with($m->mailSubject, 'Overdue'));
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->teacher));

        // once per slot: a second run the same morning sends nothing more
        $this->artisan('wat:send-review-reminders')->assertSuccessful();
        $this->assertCount(1, $this->coordinator->fresh()->notifications);
    }

    public function test_reminders_turn_overdue_after_thursday_5pm_and_stop_once_the_week_is_signed(): void
    {
        $this->plotQuizInW();
        Carbon::setTestNow('2025-09-11 18:00:00');   // Thursday after 5 PM

        $this->artisan('wat:send-review-reminders')->assertSuccessful();
        Mail::assertQueued(WatNoticeMail::class, fn ($m) => $m->recipient->is($this->coordinator) && str_starts_with($m->mailSubject, 'Overdue'));

        Carbon::setTestNow('2025-09-11 16:00:00');   // an Administrator-free sign inside the window
        $this->coordinatorSigns();
        Carbon::setTestNow('2025-09-11 18:00:00');
        $this->coordinator->notifications()->delete();
        $this->artisan('wat:send-review-reminders --force')->assertSuccessful();
        $this->assertCount(0, $this->coordinator->fresh()->notifications);
    }

    public function test_acidaa_is_reminded_about_signatures_waiting_a_day_or_more(): void
    {
        Carbon::setTestNow('2025-09-09 08:00:00');
        $this->plotQuizInW();
        $this->coordinatorSigns();
        $this->acidaa->notifications()->delete();

        Carbon::setTestNow('2025-09-10 09:00:00');   // 25 hours after the coordinator signed
        $this->artisan('wat:send-review-reminders')->assertSuccessful();

        $this->assertCount(1, $this->acidaa->fresh()->notifications);
    }

    // ── Late submission (deadlines are informational) ──────────────────────────────────────────────────

    public function test_coordinator_can_comment_and_sign_after_thursday_5pm(): void
    {
        $this->plotQuizInW();
        Carbon::setTestNow('2025-09-11 17:01:00');

        $this->actingAs($this->coordinator)->post('/class-records/wat/comment', ['section_id' => $this->section->id, 'week_start' => self::W, 'body' => 'Late.'])->assertRedirect();
        $this->coordinatorSigns()->assertRedirect();
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $this->review()->status);
    }

    public function test_coordinator_can_still_sign_right_before_thursday_5pm(): void
    {
        $this->plotQuizInW();
        Carbon::setTestNow('2025-09-11 16:59:00');

        $this->coordinatorSigns()->assertRedirect();
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $this->review()->status);
    }

    public function test_acidaa_can_sign_after_friday_noon(): void
    {
        $this->plotQuizInW();
        $this->coordinatorSigns();
        $review = $this->review();

        Carbon::setTestNow('2025-09-12 12:01:00');
        $this->actingAs($this->acidaa)->post("/inbox/wat_reviews/{$review->id}/approve", [])->assertRedirect();
        $this->assertSame(WatReview::STATUS_ACIDAA_REVIEWED, $review->fresh()->status);
    }

    public function test_deadlines_are_thursday_5pm_and_friday_noon_before_the_week(): void
    {
        $this->assertSame('2025-09-11 17:00:00', WatReview::coordinatorDeadline('2025-09-17')->toDateTimeString());
        $this->assertSame('2025-09-12 12:00:00', WatReview::acidaaDeadline('2025-09-15')->toDateTimeString());
    }

    // ── Post-review corrections: title + max score only, no re-review ─────────

    /** @param  array<int, array{id?: int, title: string, date: string, max?: float|int|null, graded?: bool}>  $rows */
    private function saveWith(array $rows, array $extra = [])
    {
        $payload = collect($rows)->values()->map(fn ($r, $i) => array_filter([
            'id' => $r['id'] ?? null,
            'grading_category_id' => $this->category->id,
            'assessment_number' => $i + 1,
            'title' => $r['title'],
            'is_graded' => $r['graded'] ?? true,
            'activity_date' => $r['date'],
            'max_score' => $r['max'] ?? 20,
        ], fn ($v) => $v !== null))->all();

        return $this->actingAs($this->teacher)->postJson("/api/v1/class-records/{$this->record->id}/quarters/1/assessments", ['assessments' => $payload] + $extra);
    }

    private function addScore(int $assessmentId, float $score): void
    {
        $quarter = \App\Models\ClassRecord\ClassRecordQuarter::where('class_record_id', $this->record->id)->where('quarter', 1)->firstOrFail();
        $student = \App\Models\ClassRecord\ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'family_name' => 'Dela Cruz', 'given_name' => 'Juan '.uniqid(),
            'sex' => 'M', 'sequence_number' => 1, 'is_active' => true,
        ]);
        \App\Models\ClassRecord\ClassRecordScore::create([
            'class_record_student_id' => $student->id, 'class_record_assessment_id' => $assessmentId, 'score' => $score,
        ]);
    }

    public function test_title_and_max_score_can_be_corrected_in_a_signed_week_and_the_chain_still_signs_without_re_review(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();
        $before = $this->review();

        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1 (corrected)', 'date' => '2025-09-16', 'max' => 25]])->assertOk();

        $quiz = ClassRecordAssessment::findOrFail($quizId);
        $this->assertSame('Quiz 1 (corrected)', $quiz->title);
        $this->assertEquals(25, $quiz->max_score);

        // still waiting on ACIDAA — no re-review — but the hash follows the corrected content
        $review = $this->review();
        $this->assertSame(WatReview::STATUS_COORDINATOR_REVIEWED, $review->status);
        $this->assertSame((int) $before->cycle, (int) $review->cycle);
        $this->assertNotSame($before->content_hash, $review->content_hash);
        $this->assertSame($review->content_hash, app(\App\Services\ClassRecord\WatReviewService::class)->contentHash($this->section->id, $this->sy->id, self::W));

        // audit note + the coordinator is told
        $this->assertTrue($review->comments->contains(fn ($c) => $c->kind === 'note' && str_contains($c->body, 'Post-review edit') && str_contains($c->body, 'Quiz 1 (corrected)')));
        $this->assertGreaterThanOrEqual(1, $this->coordinator->fresh()->notifications->count());

        // the rest of the chain signs normally (no 409 "changed after the coordinator signed")
        $this->inboxApprove($this->acidaa, $review)->assertRedirect();
        $this->inboxApprove($this->cid, $review)->assertRedirect();
        $this->assertSame(WatReview::STATUS_APPROVED, $review->fresh()->status);
    }

    public function test_saving_siblings_elsewhere_does_not_rederive_type_or_major_flag_in_a_signed_week(): void
    {
        // 20% weight split over one row is major; split over three it falls under the 10% floor
        $this->category->forceFill(['weight' => 0.20, 'max_assessments' => 1])->save();
        $quizId = $this->plotQuizInW();
        $this->assertTrue((bool) ClassRecordAssessment::findOrFail($quizId)->is_major);
        $this->coordinatorSigns();

        $this->saveWith([
            ['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16'],
            ['title' => 'Quiz 2', 'date' => '2025-09-23'],
            ['title' => 'Quiz 3', 'date' => '2025-09-24'],
        ])->assertOk();

        $this->assertTrue((bool) ClassRecordAssessment::findOrFail($quizId)->is_major, 'signed-week row keeps its stored major flag');
        $review = $this->review();
        $this->assertSame($review->content_hash, app(\App\Services\ClassRecord\WatReviewService::class)->contentHash($this->section->id, $this->sy->id, self::W));
        $this->inboxApprove($this->acidaa, $review)->assertRedirect();
        $this->inboxApprove($this->cid, $review)->assertRedirect();
        $this->assertSame(WatReview::STATUS_APPROVED, $review->fresh()->status);
    }

    public function test_an_approved_week_still_accepts_a_title_correction_and_keeps_its_signed_hash(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();
        $review = $this->review();
        $this->inboxApprove($this->acidaa, $review)->assertRedirect();
        $this->inboxApprove($this->cid, $review)->assertRedirect();
        $signedHash = $review->fresh()->content_hash;

        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1 — fixed typo', 'date' => '2025-09-16']])->assertOk();

        $this->assertSame('Quiz 1 — fixed typo', ClassRecordAssessment::findOrFail($quizId)->title);
        $this->assertSame(WatReview::STATUS_APPROVED, $this->review()->status);
        $this->assertSame($signedHash, $this->review()->content_hash);
        $this->assertTrue($this->review()->comments->contains(fn ($c) => str_contains($c->body, 'Post-review edit')));
    }

    public function test_structural_changes_in_a_signed_week_are_still_rejected_even_alongside_a_title_edit(): void
    {
        $quizId = $this->plotQuizInW();
        $this->coordinatorSigns();

        // re-date
        $this->saveWith([['id' => $quizId, 'title' => 'Renamed', 'date' => '2025-09-17']])->assertStatus(422);
        // graded → non-graded
        $this->saveWith([['id' => $quizId, 'title' => 'Renamed', 'date' => '2025-09-16', 'graded' => false, 'max' => null]])->assertStatus(422);
        // edit + a brand-new row in the signed week
        $this->saveWith([['id' => $quizId, 'title' => 'Renamed', 'date' => '2025-09-16'], ['title' => 'Quiz 2', 'date' => '2025-09-18']])->assertStatus(422);
        // edit + removing the row
        $this->saveWith([['title' => 'Other', 'date' => '2025-09-24']])->assertStatus(422);

        $this->assertSame('Quiz 1', ClassRecordAssessment::findOrFail($quizId)->title);
        $this->assertSame(0, $this->review()->comments->where('kind', 'note')->count());
    }

    public function test_changing_max_score_with_saved_scores_needs_confirmation_and_cannot_drop_below_a_saved_score(): void
    {
        $quizId = $this->plotQuizInW();
        $this->addScore($quizId, 18);
        $this->coordinatorSigns();

        // below the highest saved score: refused outright
        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16', 'max' => 15]], ['confirm_locked_score_change' => true])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'already has a score'));

        // otherwise: prompt first, nothing saved…
        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16', 'max' => 30]])
            ->assertStatus(409)->assertJson(['requires_confirmation' => true, 'confirmation' => 'locked_score_change']);
        $this->assertEquals(20, ClassRecordAssessment::findOrFail($quizId)->max_score);

        // …then saved once confirmed
        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1', 'date' => '2025-09-16', 'max' => 30]], ['confirm_locked_score_change' => true])->assertOk();
        $this->assertEquals(30, ClassRecordAssessment::findOrFail($quizId)->max_score);
        $this->assertDatabaseHas('class_record_scores', ['class_record_assessment_id' => $quizId, 'score' => 18]);
    }

    public function test_a_title_only_correction_with_saved_scores_needs_no_confirmation(): void
    {
        $quizId = $this->plotQuizInW();
        $this->addScore($quizId, 18);
        $this->coordinatorSigns();

        $this->saveWith([['id' => $quizId, 'title' => 'Quiz 1 v2', 'date' => '2025-09-16']])->assertOk();
    }
}
