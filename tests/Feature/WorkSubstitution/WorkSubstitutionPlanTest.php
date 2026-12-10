<?php

namespace Tests\Feature\WorkSubstitution;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Classroom;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\FacultyLoading\TeacherTapLog;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Services\ApprovalInboxService;
use App\Services\TeacherAttendanceService;
use App\Services\WorkSubstitution\WorkSubstitutionPlanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Delegation\Concerns\DelegationFixtures;
use Tests\TestCase;

/**
 * SWR-2026-0013 — PSHS-00-F-HRU-34 Work Substitution Plan: filing, supervisor approval, and the
 * teacher-attendance effect (absent teacher excused, substitute's tap counts).
 */
class WorkSubstitutionPlanTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use DelegationFixtures;
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private Subject $subject;
    private Classroom $room;
    private User $teacher;
    private User $substitute;
    private User $head;
    private ClassSchedule $class;

    /** A Monday. */
    private const DAY = '2026-10-12';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::DAY.' 08:00:00');

        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $this->term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-07-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $this->section = Section::create(['levelid' => 9, 'sectionname' => 'Calcium', 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
        $this->subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'CS9', 'name' => 'Computer Science 9', 'credit_units' => 3, 'lecture_hours' => 3,
            'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 9, 'sessions_per_week' => 3, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $this->room = Classroom::create([
            'school_year_id' => $this->sy->id, 'name' => 'Computer Laboratory 3', 'code' => 'CL3', 'classroom_type' => 'laboratory',
            'capacity' => 40, 'is_available' => true, 'nfc_uuid' => 'ROOM-CL3',
        ]);

        $this->head = User::factory()->create(['name' => 'Ahon, Vonna', 'emp_category' => 'Plantilla Teaching']);
        $office = Office::create(['name' => 'English Unit '.uniqid(), 'unit_head' => $this->head->id]);
        $this->head->update(['office_id' => $office->id]);

        $this->teacher = $this->userWithPermission('wsp.file', ['name' => 'Garcia, Kenneth', 'emp_category' => 'Plantilla Teaching', 'office_id' => $office->id]);
        $this->substitute = User::factory()->create(['name' => 'Payao, Loida', 'emp_category' => 'Plantilla Teaching']);

        $this->class = $this->makeClass($this->teacher, '08:20:00', '09:10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Filing ──────────────────────────────────────────────────────────────

    public function test_candidates_lists_my_classes_in_the_absence_window(): void
    {
        $this->makeClass($this->teacher, '13:30:00', '14:20:00');

        $this->actingAs($this->teacher)
            ->getJson(route('work-substitution-plans.candidates', ['date' => self::DAY, 'from' => '08:00', 'to' => '10:00']))
            ->assertOk()
            ->assertJsonCount(1, 'periods')
            ->assertJsonPath('periods.0.section_label', 'Grade 9 Calcium')
            ->assertJsonPath('periods.0.room_label', 'Computer Laboratory 3')
            ->assertJsonPath('periods.0.start_time', '08:20');
    }

    public function test_teacher_saves_a_draft_taking_section_room_and_times_from_the_loading(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $plan = WorkSubstitutionPlan::with('periods')->firstOrFail();
        $this->assertSame('draft', $plan->status);
        $period = $plan->periods->first();
        $this->assertSame('Grade 9 Calcium', $period->section_label);
        $this->assertSame('Computer Laboratory 3', $period->room_label);
        $this->assertSame('08:20:00', $period->start_time);
    }

    public function test_user_without_wsp_file_cannot_file(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('work-substitution-plans.store'), $this->payload())
            ->assertForbidden();
    }

    public function test_class_that_is_not_the_teachers_is_rejected(): void
    {
        $other = $this->makeClass($this->substitute, '10:00:00', '10:50:00');

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload(['class_schedule_id' => $other->id]))
            ->assertSessionHasErrors('periods.0.class_schedule_id');
    }

    public function test_substitute_with_a_class_at_that_time_is_rejected(): void
    {
        $this->makeClass($this->substitute, '08:00:00', '09:00:00');

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload())
            ->assertSessionHasErrors('periods.0.substitute_user_id');

        $this->assertDatabaseCount('work_substitution_plans', 0);
    }

    public function test_substitute_must_be_an_active_teaching_employee(): void
    {
        $staff = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching']);

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload(['substitute_user_id' => $staff->id]))
            ->assertSessionHasErrors('periods.0.substitute_user_id');
    }

    public function test_cannot_substitute_for_yourself(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload(['substitute_user_id' => $this->teacher->id]))
            ->assertSessionHasErrors('periods.0.substitute_user_id');
    }

    public function test_dates_older_than_yesterday_are_rejected(): void
    {
        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload(['date' => '2026-10-05', 'class_schedule_id' => null, 'section_label' => 'Grade 9 Barium']))
            ->assertSessionHasErrors('periods.0.date');
    }

    public function test_a_class_cannot_be_covered_by_two_plans(): void
    {
        $this->submittedPlan();

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload())
            ->assertSessionHasErrors('periods.0.class_schedule_id');
    }

    // ── Workflow ────────────────────────────────────────────────────────────

    public function test_submit_snapshots_the_unit_head_as_approver_and_notifies_them(): void
    {
        $plan = $this->draftPlan();

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.submit', $plan), [])
            ->assertSessionHasNoErrors();

        $plan->refresh();
        $this->assertSame('submitted', $plan->status);
        $this->assertSame($this->head->id, $plan->approver_user_id);
        $this->assertDatabaseHas('digital_signatures', ['signable_type' => WorkSubstitutionPlan::class, 'signable_id' => $plan->id, 'signer_id' => $this->teacher->id]);
        $this->assertSame(1, $this->head->notifications()->count());
    }

    public function test_submit_fails_when_the_teacher_is_the_unit_head_and_there_is_no_cid_chief(): void
    {
        $plan = $this->draftPlan();
        Office::findOrFail($this->teacher->office_id)->update(['unit_head' => $this->teacher->id]);

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.submit', $plan), [])
            ->assertSessionHasErrors('plan');

        $this->assertSame('draft', $plan->fresh()->status);
    }

    public function test_only_the_approver_can_approve_and_the_pin_is_checked(): void
    {
        $plan = $this->submittedPlan();

        $this->actingAs($this->teacher)->post(route('work-substitution-plans.approve', $plan), [])->assertSessionHasErrors('plan');
        $this->actingAs($this->substitute)->post(route('work-substitution-plans.approve', $plan), [])->assertSessionHasErrors('plan');

        $this->head->update(['signature_pin' => bcrypt('123456')]);
        $this->actingAs($this->head)->post(route('work-substitution-plans.approve', $plan), ['pin' => '000000'])->assertSessionHasErrors('pin');
        $this->assertSame('submitted', $plan->fresh()->status);

        $this->actingAs($this->head)->post(route('work-substitution-plans.approve', $plan), ['pin' => '123456'])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame('approved', $plan->status);
        $this->assertSame($this->head->id, $plan->approved_by_id);
        $this->assertSame(1, $this->substitute->notifications()->count());
        $this->assertSame(1, $this->teacher->notifications()->count());
    }

    public function test_returned_plan_can_be_edited_and_resubmitted(): void
    {
        $plan = $this->submittedPlan();

        $this->actingAs($this->head)
            ->post(route('work-substitution-plans.return', $plan), ['reason' => 'Add the activity link'])
            ->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame('returned', $plan->status);
        $this->assertSame('Add the activity link', $plan->returned_reason);

        $this->actingAs($this->teacher)
            ->put(route('work-substitution-plans.update', $plan), $this->payloadBody(['activities' => 'Close reading + link']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->post(route('work-substitution-plans.submit', $plan), [])->assertSessionHasNoErrors();

        $plan->refresh();
        $this->assertSame('submitted', $plan->status);
        $this->assertNull($plan->returned_reason);
        $this->assertSame('Close reading + link', $plan->periods->first()->activities);
    }

    public function test_a_submitted_plan_cannot_be_edited(): void
    {
        $plan = $this->submittedPlan();

        $this->actingAs($this->teacher)
            ->put(route('work-substitution-plans.update', $plan), $this->payloadBody())
            ->assertForbidden();
    }

    public function test_cancelling_an_approved_plan_removes_the_excuse(): void
    {
        $plan = $this->approvedPlan();

        $this->actingAs($this->teacher)->post(route('work-substitution-plans.cancel', $plan))->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $plan->fresh()->status);
        $row = app(TeacherAttendanceService::class)->todaySchedules()->first();
        $this->assertNotSame('excused', $row['tap_status']);
    }

    public function test_substitute_records_accomplished_and_remarks_but_strangers_cannot(): void
    {
        $plan = $this->approvedPlan();
        $period = $plan->periods->first();

        $this->actingAs(User::factory()->create())
            ->patch(route('work-substitution-plans.accomplished', $period), ['accomplished' => true])
            ->assertSessionHasErrors('period');

        $this->actingAs($this->substitute)
            ->patch(route('work-substitution-plans.accomplished', $period), ['accomplished' => true, 'remarks' => 'Done, 2 absent'])
            ->assertSessionHasNoErrors();

        $period->refresh();
        $this->assertTrue($period->accomplished);
        $this->assertSame('Done, 2 absent', $period->remarks);
    }

    public function test_plan_visibility(): void
    {
        $plan = $this->approvedPlan();

        $this->actingAs($this->teacher)->get(route('work-substitution-plans.show', $plan))->assertOk();
        $this->actingAs($this->head)->get(route('work-substitution-plans.show', $plan))->assertOk();
        $this->actingAs($this->substitute)->get(route('work-substitution-plans.show', $plan))->assertOk();
        $this->actingAs(User::factory()->create())->get(route('work-substitution-plans.show', $plan))->assertForbidden();
    }

    public function test_pdf_renders_for_the_teacher(): void
    {
        $plan = $this->approvedPlan();

        $this->actingAs($this->teacher)
            ->get(route('work-substitution-plans.pdf', $plan))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    // ── Approvals inbox ─────────────────────────────────────────────────────

    public function test_unit_head_sees_and_approves_the_plan_from_the_inbox(): void
    {
        $plan = $this->submittedPlan();

        $tabs = (new ApprovalInboxService($this->head))->getPendingItems();
        $tab = collect($tabs)->firstWhere('type', 'work_substitution_plans');
        $this->assertNotNull($tab);
        $this->assertSame($plan->id, $tab['items'][0]['id']);

        $this->actingAs($this->head)
            ->post(route('approvals.approve', ['type' => 'work_substitution_plans', 'id' => $plan->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $plan->fresh()->status);
    }

    public function test_someone_else_cannot_act_on_the_plan_in_the_inbox(): void
    {
        $plan = $this->submittedPlan();

        $this->actingAs($this->substitute)
            ->post(route('approvals.approve', ['type' => 'work_substitution_plans', 'id' => $plan->id]))
            ->assertForbidden();
    }

    // ── Delegation of the unit head's approval ──────────────────────────────

    private function coverHead(User $delegate): void
    {
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['work_substitution_plans']]);
        $r = $this->acceptedRequest($this->head, $delegate, ['starts' => now()->toDateString()]);
        app(\App\Services\Delegation\DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_a_delegate_approves_the_plan_as_themselves(): void
    {
        $delegate = $this->emp();
        $this->coverHead($delegate);
        $plan = $this->submittedPlan();

        $this->actingAs($delegate)->postJson("/inbox/work_substitution_plans/{$plan->id}/approve");

        $this->assertSame('approved', $plan->fresh()->status);
        $this->assertSame($delegate->id, (int) $plan->fresh()->approved_by_id);
        $this->assertSame(1, \App\Models\DelegationAction::where('delegate_id', $delegate->id)->count());
    }

    public function test_the_teacher_cannot_approve_their_own_plan_by_proxy_and_strangers_are_refused(): void
    {
        $this->coverHead($this->teacher);
        $plan = $this->submittedPlan();

        $this->actingAs($this->teacher)->postJson("/inbox/work_substitution_plans/{$plan->id}/approve")->assertForbidden();
        $this->actingAs($this->emp())->postJson("/inbox/work_substitution_plans/{$plan->id}/approve")->assertForbidden();
        $this->assertSame('submitted', $plan->fresh()->status);
    }

    // ── Teacher attendance ──────────────────────────────────────────────────

    public function test_absent_teacher_is_excused_and_the_substitute_is_expected(): void
    {
        $this->approvedPlan();

        $row = app(TeacherAttendanceService::class)->todaySchedules()->firstWhere('id', $this->class->id);

        $this->assertSame('excused', $row['tap_status']);
        $this->assertTrue($row['excused']);
        $this->assertSame('Payao, Loida', $row['substitute']);
    }

    public function test_substitute_taps_for_the_covered_class_and_it_counts_for_them(): void
    {
        $plan = $this->approvedPlan();
        Carbon::setTestNow(self::DAY.' 08:18:00');

        $result = app(TeacherAttendanceService::class)->tap('ROOM-CL3', $this->substitute);

        $this->assertSame('on_time', $result['status']);
        $tap = TeacherTapLog::firstOrFail();
        $this->assertSame($this->substitute->id, $tap->user_id);
        $this->assertSame($this->class->id, $tap->class_schedule_id);
        $this->assertSame($plan->periods->first()->id, $tap->work_substitution_period_id);

        // the class shows as taped (by the substitute) and still flagged excused for the teacher
        $row = app(TeacherAttendanceService::class)->todaySchedules()->firstWhere('id', $this->class->id);
        $this->assertSame('on_time', $row['tap_status']);
        $this->assertTrue($row['excused']);
    }

    public function test_without_a_plan_the_other_teacher_cannot_tap_the_class(): void
    {
        Carbon::setTestNow(self::DAY.' 08:18:00');

        $result = app(TeacherAttendanceService::class)->tap('ROOM-CL3', $this->substitute);

        $this->assertSame('no_match', $result['status']);
    }

    public function test_a_plan_that_is_not_yet_approved_does_not_excuse_or_allow_the_substitute(): void
    {
        $this->submittedPlan();
        Carbon::setTestNow(self::DAY.' 08:18:00');

        $row = app(TeacherAttendanceService::class)->todaySchedules()->firstWhere('id', $this->class->id);
        $this->assertNotSame('excused', $row['tap_status']);
        $this->assertSame('no_match', app(TeacherAttendanceService::class)->tap('ROOM-CL3', $this->substitute)['status']);
    }

    public function test_absent_teacher_tapping_anyway_keeps_their_own_status(): void
    {
        $this->approvedPlan();
        Carbon::setTestNow(self::DAY.' 08:18:00');

        app(TeacherAttendanceService::class)->tap('ROOM-CL3', $this->teacher);

        $row = app(TeacherAttendanceService::class)->todaySchedules()->firstWhere('id', $this->class->id);
        $this->assertSame('on_time', $row['tap_status']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function makeClass(User $teacher, string $start, string $end): ClassSchedule
    {
        return ClassSchedule::create([
            'user_id' => $teacher->id, 'subject_id' => $this->subject->id, 'section_id' => $this->section->id,
            'classroom_id' => $this->room->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'entry_type' => 'class', 'day_of_week' => 'Monday', 'start_time' => $start, 'end_time' => $end, 'status' => 'active',
        ]);
    }

    private function payloadBody(array $period = []): array
    {
        return [
            'reason' => 'Attend MANCOM Meeting',
            'periods' => [array_merge([
                'date' => self::DAY,
                'class_schedule_id' => $this->class->id,
                'start_time' => '08:20',
                'end_time' => '09:10',
                'substitute_user_id' => $this->substitute->id,
                'activities' => 'Close Reading Activity',
                'expected_output' => 'Recorded answers in the notebook.',
            ], $period)],
        ];
    }

    private function payload(array $period = []): array
    {
        return $this->payloadBody($period);
    }

    private function draftPlan(): WorkSubstitutionPlan
    {
        return app(WorkSubstitutionPlanService::class)->save($this->teacher, $this->payloadBody());
    }

    private function submittedPlan(): WorkSubstitutionPlan
    {
        $plan = $this->draftPlan();

        return app(WorkSubstitutionPlanService::class)->submit($plan, $this->teacher, null);
    }

    private function approvedPlan(): WorkSubstitutionPlan
    {
        $plan = $this->submittedPlan();

        return app(WorkSubstitutionPlanService::class)->approve($plan, $this->head, null)->load('periods');
    }

    private function userWithPermission(string $name, array $attrs = []): User
    {
        $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'Work Substitution', 'description' => $name]);
        $role = Role::create(['name' => 'WSP Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(array_merge(['email_verified_at' => now()], $attrs));
        $user->roles()->attach($role);

        return $user->fresh();
    }

    public function test_the_show_page_hands_the_signers_own_signature_to_the_pin_modal(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/teacher.png', 'png-bytes');
        $this->teacher->forceFill(['electronic_signature' => 'signatures/teacher.png'])->save();
        $plan = $this->draftPlan();

        $this->actingAs($this->teacher)->get(route('work-substitution-plans.show', $plan))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('signatureUri', 'data:image/png;base64,'.base64_encode('png-bytes')));
    }

    public function test_the_signature_is_null_when_the_user_has_none_saved(): void
    {
        Storage::fake('s3');
        $plan = $this->draftPlan();

        $this->actingAs($this->teacher)->get(route('work-substitution-plans.show', $plan))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('signatureUri', null));
    }

    public function test_the_owner_of_a_draft_gets_the_edit_and_submit_actions_on_every_load(): void
    {
        $plan = $this->draftPlan();

        foreach ([self::DAY.' 08:00:00', self::DAY.' 16:45:00', '2026-10-13 07:00:00'] as $now) {
            Carbon::setTestNow($now);
            $this->actingAs($this->teacher)->get(route('work-substitution-plans.show', $plan))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('plan.status', 'draft')->where('can.edit', true)->where('can.cancel', true));
        }
    }

    public function test_my_plans_list_offers_edit_only_on_my_editable_plans(): void
    {
        $draft = $this->draftPlan();

        $this->actingAs($this->teacher)->get(route('work-substitution-plans.index'))
            ->assertInertia(fn ($page) => $page->where('mine.0.id', $draft->id)->where('mine.0.can_edit', true));

        $submitted = app(WorkSubstitutionPlanService::class)->submit($draft, $this->teacher, null);
        $this->actingAs($this->teacher)->get(route('work-substitution-plans.index'))
            ->assertInertia(fn ($page) => $page->where('mine.0.status', 'submitted')->where('mine.0.can_edit', false));

        // The supervisor sees the plan under "To Approve" but never gets an Edit action for it.
        $this->actingAs($this->head)->get(route('work-substitution-plans.index'))
            ->assertInertia(fn ($page) => $page->where('toApprove.0.id', $submitted->id)->where('toApprove.0.can_edit', false));
    }
}
