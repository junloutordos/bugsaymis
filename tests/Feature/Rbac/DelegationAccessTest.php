<?php

namespace Tests\Feature\Rbac;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\WatReview;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use App\Services\ClassRecord\QuarterApprovalService;
use App\Services\DigitalSignatureService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\Rbac\DelegationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

/**
 * Access Control → Delegations, enforced where the work happens: Class Records, ILA, the Weekly
 * Assessment Tracker and Homeroom Attendance. The delegate always stays themselves.
 */
class DelegationAccessTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;
    use \Tests\Support\GivesTeachingLoad;
    use \Tests\Support\AssumesSignatureImage;

    private User $admin;
    private User $teacher;
    private User $sub;
    private Section $section;
    private ClassRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        Carbon::setTestNow('2025-09-09 10:00:00');

        $this->admin = $this->superAdmin();
        $this->teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $this->sub = User::factory()->create(['name' => 'Sam Sub']);
        $this->section = $this->makeSection();
        $this->record = $this->makeRecord($this->teacher, $this->section);
        $this->makeQuarter($this->record, 1);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function delegate(array $modules, ?User $delegator = null, ?User $delegate = null)
    {
        return app(DelegationService::class)->create($this->admin, $delegator ?? $this->teacher, $delegate ?? $this->sub, $modules);
    }

    private function saveQuiz(User $user)
    {
        return $this->actingAs($user)->postJson("/api/v1/class-records/{$this->record->id}/quarters/1/assessments", ['assessments' => [[
            'grading_category_id' => $this->category->id, 'assessment_number' => 1, 'title' => 'Quiz 1',
            'is_graded' => true, 'activity_date' => '2025-09-16', 'max_score' => 20,
        ]]]);
    }

    // ── Class Records ─────────────────────────────────────────────────────────

    public function test_a_stranger_cannot_open_or_edit_the_record(): void
    {
        $this->actingAs($this->sub)->get(route('class-records.page.show', $this->record))->assertForbidden();
        $this->saveQuiz($this->sub)->assertForbidden();
    }

    public function test_delegate_opens_and_edits_the_covered_teachers_record_as_themselves(): void
    {
        $this->delegate(['class_records']);

        $this->actingAs($this->sub)->get(route('class-records.page.show', $this->record))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('coveringFor', 'Tess Teacher')->where('isAdmin', false));

        $this->saveQuiz($this->sub)->assertOk();
        $this->assertSame(1, ClassRecordAssessment::where('title', 'Quiz 1')->count());
        $this->assertSame($this->teacher->id, $this->record->fresh()->teacher_id, 'the record stays the teacher\'s');
    }

    public function test_the_owner_sees_no_covering_banner_on_their_own_record(): void
    {
        $this->delegate(['class_records']);

        $this->actingAs($this->teacher)->get(route('class-records.page.show', $this->record))
            ->assertOk()->assertInertia(fn ($p) => $p->where('coveringFor', null));
    }

    public function test_access_stops_when_the_delegation_is_ended(): void
    {
        $d = $this->delegate(['class_records']);
        $this->actingAs($this->sub)->get(route('class-records.page.show', $this->record))->assertOk();

        app(DelegationService::class)->end($this->admin, $d, 'back at work');

        $this->actingAs($this->sub)->get(route('class-records.page.show', $this->record))->assertForbidden();
        $this->saveQuiz($this->sub)->assertForbidden();
    }

    public function test_a_delegation_for_another_module_does_not_open_class_records(): void
    {
        $this->delegate(['wat', 'homeroom_attendance']);

        $this->actingAs($this->sub)->get(route('class-records.page.show', $this->record))->assertForbidden();
    }

    public function test_cover_does_not_leak_to_other_teachers_records(): void
    {
        $this->delegate(['class_records']);
        $otherRecord = $this->makeRecord(User::factory()->create(), $this->makeSection());

        $this->actingAs($this->sub)->get(route('class-records.page.show', $otherRecord))->assertForbidden();
    }

    public function test_covered_records_appear_in_the_delegates_list_and_my_teaching_load_flags_the_teachers(): void
    {
        $this->delegate(['class_records']);
        $mine = $this->makeRecord($this->sub, $this->makeSection());
        $stranger = $this->makeRecord(User::factory()->create(), $this->makeSection());

        $this->actingAs($this->sub)->get(route('class-records.page.index'))
            ->assertOk()
            ->assertInertia(function ($p) use ($mine, $stranger) {
                $ids = collect($p->toArray()['props']['classRecords']['data'])->pluck('id')->all();
                $this->assertEqualsCanonicalizing([$this->record->id, $mine->id], $ids);
                $this->assertNotContains($stranger->id, $ids);
                $p->where('coveredTeacherIds', [$this->teacher->id]);
            });

        $api = $this->actingAs($this->sub)->getJson(route('class-records.index'))->assertOk();
        $this->assertEqualsCanonicalizing([$this->record->id, $mine->id], collect($api->json('data'))->pluck('id')->all());
    }

    public function test_delegate_creates_a_class_record_owned_by_the_covered_teacher_only_while_covering(): void
    {
        $subject = $this->makeSubject();
        $section = $this->makeSection();
        $payload = [
            'grading_option_id' => $this->record->grading_option_id,
            'items' => [['subject_id' => $subject->id, 'section_id' => $section->id, 'teacher_id' => $this->teacher->id]],
        ];

        $schoolYearId = \App\Models\FacultyLoading\SchoolYear::where('is_current', true)->value('id');
        $this->giveTeachingLoad($this->sub, $subject->id, $section->id, $schoolYearId);
        $this->giveTeachingLoad($this->teacher, $subject->id, $section->id, $schoolYearId, '2nd_semester'); // one teacher per slot per term

        // no delegation: teacher_id is ignored, the record lands on the caller
        $this->actingAs($this->sub)->postJson(route('class-records.bulk-store'), $payload)->assertStatus(201);
        $this->assertSame($this->sub->id, ClassRecord::where('subject_id', $subject->id)->value('teacher_id'));
        ClassRecord::where('subject_id', $subject->id)->delete();

        $this->delegate(['class_records']);
        $this->actingAs($this->sub)->postJson(route('class-records.bulk-store'), $payload)->assertStatus(201);
        $this->assertSame($this->teacher->id, ClassRecord::where('subject_id', $subject->id)->value('teacher_id'));
    }

    public function test_ila_needs_its_own_module(): void
    {
        $this->delegate(['class_records']);
        $this->assertTrue($this->record->canEdit($this->sub));
        $this->assertFalse($this->record->canEdit($this->sub, null, 'ila'));

        $this->delegate(['ila']);
        app(DelegationService::class)->flush();
        $this->assertTrue($this->record->canEdit($this->sub, null, 'ila'));
    }

    // ── Weekly Assessment Tracker ─────────────────────────────────────────────

    public function test_delegate_acts_as_coordinator_stage_of_the_covered_coordinator(): void
    {
        $coordinator = $this->makeCoordinator($this->section);
        $comment = fn (User $u) => $this->actingAs($u)->post('/class-records/wat/comment', [
            'section_id' => $this->section->id, 'week_start' => '2025-09-15', 'body' => 'Please add a quiz.',
        ]);

        $comment($this->sub)->assertForbidden();

        $this->delegate(['wat'], $coordinator);
        $comment($this->sub)->assertRedirect();
        $this->assertSame(WatReview::STATUS_IN_REVIEW, WatReview::where('section_id', $this->section->id)->value('status'));
        $this->assertDatabaseHas('wat_review_comments', ['author_id' => $this->sub->id, 'body' => 'Please add a quiz.']);
    }

    public function test_wat_index_opens_for_a_delegate_of_the_coordinator(): void
    {
        $coordinator = $this->makeCoordinator($this->section);
        $this->actingAs($this->sub)->get('/class-records/wat')->assertForbidden();

        $this->delegate(['wat'], $coordinator);
        $this->actingAs($this->sub)->get('/class-records/wat')
            ->assertOk()->assertInertia(fn ($p) => $p->where('isCoordinator', true));
    }

    public function test_my_tracker_of_a_covered_teacher_needs_the_delegation(): void
    {
        $url = route('class-records.wat.my-tracker', ['teacher' => $this->teacher->id]);
        $this->actingAs($this->sub)->get($url)->assertForbidden();

        $this->delegate(['wat']);
        $this->actingAs($this->sub)->get($url)->assertOk()->assertInertia(fn ($p) => $p
            ->where('teacherId', $this->teacher->id)->has('coveredTeachers', 1));
    }

    // ── Homeroom Attendance ───────────────────────────────────────────────────

    public function test_homeroom_attendance_scope_follows_the_homeroom_attendance_delegation(): void
    {
        $adviser = $this->makeCoordinator($this->section);
        $term = AcademicTerm::where('school_year_id', $this->sy->id)->first();
        $roster = app(RosterService::class);

        $this->assertFalse($roster->canAccessSection($this->sub, $this->section->id, $term->id));

        $this->delegate(['wat'], $adviser);
        $this->assertFalse($roster->canAccessSection($this->sub, $this->section->id, $term->id), 'a WAT delegation is not an attendance delegation');

        $this->delegate(['homeroom_attendance'], $adviser);
        app(DelegationService::class)->flush();
        $this->assertTrue($roster->canAccessSection($this->sub, $this->section->id, $term->id));
        $this->assertTrue($roster->myAdvisorySections($this->sub, $term->id, $this->sy->id)->contains('id', $this->section->id));
    }

    // ── Signing: the delegate signs as themselves, "for" the teacher ──────────

    private function setPin(User $user, string $pin): void
    {
        app(DigitalSignatureService::class)->setPin($user, $pin);
    }

    public function test_a_delegate_without_their_own_pin_cannot_submit_for_the_teacher(): void
    {
        $this->delegate(['class_records']);

        try {
            app(QuarterApprovalService::class)->submit($this->record, 1, $this->sub->fresh(), null);
            $this->fail('expected the missing PIN to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $this->assertDatabaseCount('class_record_quarter_approvals', 0);
    }

    public function test_a_delegate_signs_with_their_own_pin_never_the_teachers(): void
    {
        $this->setPin($this->teacher, '654321');
        $this->setPin($this->sub, '123456');
        $this->delegate(['class_records']);

        try {
            app(QuarterApprovalService::class)->submit($this->record, 1, $this->sub->fresh(), '654321');   // the teacher's PIN
            $this->fail('the teacher\'s PIN must not work for the delegate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $approval = app(QuarterApprovalService::class)->submit($this->record, 1, $this->sub->fresh(), '123456');

        $this->assertSame($this->sub->id, $approval->requested_by_id);
        $sig = DigitalSignature::where('signable_id', $approval->id)->firstOrFail();
        $this->assertSame($this->sub->id, $sig->signer_id, 'the signer is the delegate, not the teacher');
        $this->assertSame($this->teacher->id, $sig->metadata['on_behalf_of']);
        $this->assertSame('Tess Teacher', $sig->metadata['on_behalf_of_name']);
        $this->assertSame('class_records', $sig->metadata['delegation_module']);
    }

    public function test_the_printed_footer_shows_the_delegate_as_signing_for_the_teacher(): void
    {
        $this->setPin($this->sub, '123456');
        $this->delegate(['class_records']);
        $this->unitHeadFor($this->teacher);
        $this->makeAcidaa();
        $this->cidChief();

        app(QuarterApprovalService::class)->submit($this->record, 1, $this->sub->fresh(), '123456');

        $quarter = ClassRecordQuarter::where('class_record_id', $this->record->id)->where('quarter', 1)->firstOrFail();
        $prepared = app(ClassRecordFooterBuilder::class)->build($this->record->fresh(), $quarter)['signatories'][0];

        $this->assertTrue($prepared['signed']);
        $this->assertStringContainsStringIgnoringCase('Sub', $prepared['name']);
        $this->assertStringContainsString('for Tess Teacher', $prepared['position']);
    }

    public function test_a_teacher_signing_their_own_work_carries_no_on_behalf_marker(): void
    {
        $this->delegate(['class_records']);   // a delegation exists, but the teacher signs for themselves

        $this->setPin($this->teacher, '123456');
        $approval = app(QuarterApprovalService::class)->submit($this->record, 1, $this->teacher->fresh(), '123456');
        $sig = DigitalSignature::where('signable_id', $approval->id)->firstOrFail();

        $this->assertSame($this->teacher->id, $sig->signer_id);
        $this->assertArrayNotHasKey('on_behalf_of', $sig->metadata);
    }

    public function test_the_panel_tells_a_delegate_who_they_are_signing_for(): void
    {
        $this->delegate(['class_records']);
        $svc = app(QuarterApprovalService::class);

        $this->assertSame('Tess Teacher', $svc->panel($this->record, $this->sub)['signing_for']);
        $this->assertNull($svc->panel($this->record, $this->teacher)['signing_for']);
        $this->assertTrue($svc->panel($this->record, $this->sub)['quarters'][1]['can_submit']);
    }

    public function test_an_ended_delegation_can_no_longer_submit(): void
    {
        $this->setPin($this->sub, '123456');
        $d = $this->delegate(['class_records']);
        app(DelegationService::class)->end($this->admin, $d);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(QuarterApprovalService::class)->submit($this->record, 1, $this->sub->fresh(), '123456');
    }

    public function test_wat_coordinator_review_by_a_delegate_is_signed_by_the_delegate_for_the_coordinator(): void
    {
        $coordinator = $this->makeCoordinator($this->section);
        $this->delegate(['wat'], $coordinator);
        $sign = fn (array $extra = []) => $this->actingAs($this->sub)->post('/class-records/wat/coordinator-review', [
            'section_id' => $this->section->id, 'week_start' => '2025-09-15',
        ] + $extra);

        // no PIN of their own → refused, nothing signed
        $sign()->assertSessionHasErrors('pin');
        $this->assertSame(0, DigitalSignature::where('signable_type', WatReview::class)->count());

        $this->setPin($this->sub, '123456');
        $sign(['pin' => '123456'])->assertSessionHasNoErrors();

        $review = WatReview::where('section_id', $this->section->id)->firstOrFail();
        $this->assertSame($this->sub->id, (int) $review->coordinator_by_id);
        $sig = DigitalSignature::where('signable_type', WatReview::class)->firstOrFail();
        $this->assertSame($this->sub->id, $sig->signer_id);
        $this->assertSame($coordinator->id, $sig->metadata['on_behalf_of']);
        $this->assertSame('wat', $sig->metadata['delegation_module']);
    }
}
