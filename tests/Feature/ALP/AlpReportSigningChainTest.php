<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\ALP\AlpSession;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpReportSigningService;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** SWR-2026-0066/0068/0069: every report is signed in order, by the people printed on it, for what it says. */
class AlpReportSigningChainTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private SchoolYear $sy;
    private User $adviser;
    private User $coordinator;
    private User $acidsa;
    private AlpProgramCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-06', 'end_date' => '2027-05-10', 'is_current' => true, 'status' => 'active']);
        SchoolYearQuarter::updateOrCreate(['school_year_id' => $this->sy->id, 'quarter' => 1], ['start_date' => null, 'end_date' => '2026-09-30']);
        SchoolYearQuarter::updateOrCreate(['school_year_id' => $this->sy->id, 'quarter' => 2], ['start_date' => '2026-10-05', 'end_date' => '2026-12-18']);

        $this->adviser = $this->user(['alp.view', 'alp.advise']);
        $this->coordinator = $this->user(['alp.view']);
        $this->acidsa = $this->user(['alp.view']);
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-07-06', 'end_date' => '2026-12-18', 'is_current' => true]);
        $cat = DesignationCategory::firstOrCreate(['code' => 'SUPV'], ['name' => 'SUPV', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'ACIDSA'], ['designation_category_id' => $cat->id, 'name' => 'ACIDSA', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $this->acidsa->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $this->acidsa->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'load_units' => 3, 'description' => 'ACIDSA', 'designation_id' => $designation->id]);

        $program = AlpProgram::create(['code' => 'ALP-X', 'name' => 'Chess Club', 'status' => 'active']);
        $this->cycle = AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited',
            'adviser_id' => $this->adviser->id, 'coordinator_id' => $this->coordinator->id]);
    }

    private function user(array $permissions): User
    {
        $role = Role::create(['name' => 'Chain'.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id);
        }
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => Hash::make('123456')])->save();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function store(string $type, string $period = '1st Quarter', array $extra = [])
    {
        return $this->actingAs($this->adviser)->post(route('alp.reports.store', $this->cycle), $extra + ['report_type' => $type, 'period' => $period, 'status' => 'submitted']);
    }

    private function report(): AlpReport
    {
        return AlpReport::latest('id')->firstOrFail();
    }

    private function sign(User $user, AlpReport $report)
    {
        return $this->actingAs($user)->post(route('alp.reports.approve', [$this->cycle->id, $report->id]), ['pin' => '123456']);
    }

    private function signedStages(AlpReport $report): array
    {
        return collect(app(AlpReportSigningService::class)->status($report->fresh()))->where('state', 'signed')->pluck('stage')->values()->all();
    }

    public function test_signatures_go_adviser_then_coordinator_then_acidsa(): void
    {
        $this->store('accomplishment')->assertSessionHasNoErrors();
        $report = $this->report();

        $this->sign($this->coordinator, $report)->assertForbidden();
        $this->sign($this->acidsa, $report)->assertForbidden();
        $this->sign($this->adviser, $report)->assertRedirect();
        $this->assertSame('submitted', $report->fresh()->status);
        $this->sign($this->coordinator, $report)->assertRedirect();
        $this->sign($this->acidsa, $report)->assertRedirect();

        $this->assertSame('approved', $report->fresh()->status);
        $this->assertSame(['adviser', 'coordinator', 'acidsa'], $this->signedStages($report));
    }

    public function test_an_administrator_cannot_sign_for_someone_else(): void
    {
        $this->store('accomplishment');
        $admin = $this->user(['alp.view', 'alp.manage', 'alp.approve']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->sign($admin, $this->report())->assertForbidden();
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_accreditation_signatures_do_not_print_on_an_unsigned_report(): void
    {
        $this->store('accomplishment');
        $report = $this->report();
        app(\App\Services\DigitalSignatureService::class)->sign($this->adviser, AlpProgramCycle::class, $this->cycle->id, 'Accreditation', 'x', ['stage' => 'adviser_submission']);

        $this->assertSame([], app(AlpReportSigningService::class)->printed($report)['dates']);

        $this->sign($this->adviser, $report);
        $this->assertSame(['adviser'], array_keys(app(AlpReportSigningService::class)->printed($report->fresh())['dates']));
    }

    public function test_changing_the_content_voids_earlier_signatures(): void
    {
        $row = fn (string $text) => ['data' => ['assessment' => [['strength' => $text]]]];
        $this->store('accomplishment', '1st Quarter', $row('Good'));
        $report = $this->report();
        $this->sign($this->adviser, $report);

        $this->store('accomplishment', '1st Quarter', $row('Different'));

        $this->assertSame([], $this->signedStages($report));
        $this->sign($this->coordinator, $report)->assertForbidden();
    }

    public function test_a_signer_can_return_a_report_and_it_cannot_be_signed_until_resubmitted(): void
    {
        $this->store('accomplishment');
        $report = $this->report();

        app(AlpReportSigningService::class)->returnReport($report, $this->adviser, 'Add the October activity');

        $this->assertSame('returned', $report->fresh()->status);
        $this->sign($this->adviser, $report)->assertStatus(422);
    }

    public function test_accomplishment_lists_only_the_periods_activities(): void
    {
        foreach (['2026-08-10' => 'August', '2026-11-10' => 'November'] as $date => $title) {
            $this->cycle->activities()->create(['title' => $title, 'activity_type' => 'major', 'start_date' => $date, 'end_date' => $date, 'status' => 'completed', 'prepared_by' => $this->adviser->id]);
        }

        $remarks = ['data' => ['remarks' => $this->cycle->activities()->pluck('id')->mapWithKeys(fn ($id) => [$id => 'Fully Implemented'])->all()]];
        $this->store('accomplishment', '1st Quarter', $remarks);
        $this->assertSame(['August'], array_column($this->report()->data['activities'], 'title'));
        $this->store('accomplishment', '1st Semester', $remarks);
        $this->assertSame(['August', 'November'], array_column($this->report()->data['activities'], 'title'));
    }

    public function test_a_period_without_calendar_dates_or_an_unknown_period_is_refused(): void
    {
        $this->store('accomplishment', '3rd Quarter')->assertSessionHasErrors('period');
        $this->store('accomplishment', 'Q9')->assertSessionHasErrors('period');
        $this->store('accomplishment', 'November 2026')->assertSessionHasErrors('period'); // months are for attendance only
        $this->assertSame(0, AlpReport::count());
    }

    public function test_attendance_summary_and_infractions_count_only_the_period(): void
    {
        $members = [];
        foreach (['ana', 'ben'] as $name) {
            $studentId = (int) \Illuminate\Support\Facades\DB::table('students')->insertGetId(['lastname' => $name, 'firstname' => 'x']);
            $members[$name] = $this->cycle->memberships()->create(['student_id' => $studentId, 'school_year_id' => $this->sy->id, 'status' => 'active']);
        }
        foreach (['2026-08-10' => ['present', 'present'], '2026-11-10' => ['absent', 'present'], '2026-11-17' => ['cutting', 'present']] as $date => $statuses) {
            $session = AlpSession::create(['alp_program_cycle_id' => $this->cycle->id, 'session_date' => $date, 'status' => 'held', 'created_by' => $this->adviser->id]);
            foreach (array_values($members) as $i => $member) {
                $session->attendance()->create(['alp_membership_id' => $member->id, 'status' => $statuses[$i]]);
            }
        }

        $this->store('attendance_summary', 'November 2026')->assertSessionHasNoErrors();
        $rows = collect($this->report()->data['rows'])->keyBy('membership_id');
        $this->assertSame(2, $rows[$members['ana']->id]['sessions']);
        $this->assertSame(0, $rows[$members['ana']->id]['present']);
        $this->assertSame(2, $rows[$members['ben']->id]['present']);

        $this->store('attendance_infractions', 'November 2026')->assertSessionHasNoErrors();
        $rows = $this->report()->data['rows'];
        $this->assertSame([$members['ana']->id], array_column($rows, 'membership_id'));
        $this->assertSame([1, 1, 0], [$rows[0]['absent'], $rows[0]['cutting'], $rows[0]['tardy']]);
        $this->assertSame(['Nov 10 (absent)', 'Nov 17 (cutting)'], $rows[0]['dates']);

        $html = app(\App\Services\ALP\AlpPdfService::class)->reportHtml($this->report());
        $this->assertStringContainsString('ATTENDANCE INFRACTIONS', $html);
        $this->assertStringContainsString('Nov 17 (cutting)', $html);
    }

    public function test_a_not_applicable_financial_report_prints_na_and_needs_an_empty_ledger(): void
    {
        $this->store('financial', 'Year-end', ['not_applicable' => true])->assertSessionHasNoErrors();
        $html = app(\App\Services\ALP\AlpPdfService::class)->reportHtml($this->report());
        $this->assertStringContainsString('N/A', $html);
        $this->assertStringNotContainsString('PHP 0.00', $html);

        $this->cycle->financialEntries()->create(['transaction_date' => '2026-08-01', 'entry_type' => 'income', 'category' => 'membership_fees', 'description' => 'Dues', 'amount' => 100, 'recorded_by' => $this->adviser->id]);
        $this->store('financial', '1st Semester', ['not_applicable' => true])->assertSessionHasErrors('not_applicable');
    }

    public function test_the_financial_adviser_waits_for_the_officers(): void
    {
        $this->store('financial', 'Year-end');
        $report = $this->report();

        $this->sign($this->adviser, $report)->assertForbidden();
        $this->assertSame('treasurer', app(AlpReportSigningService::class)->nextStage($report)['stage']);
    }

    public function test_the_approvals_inbox_shows_a_report_only_to_the_next_signer(): void
    {
        $this->store('accomplishment');
        $ids = fn (User $user) => collect((new ApprovalInboxService($user, personal: true))->getPendingItems())->firstWhere('type', 'alp_reports')['items'] ?? [];

        $this->assertCount(1, $ids($this->adviser));
        $this->assertCount(0, $ids($this->coordinator));
        $this->sign($this->adviser, $this->report());
        $this->assertCount(0, $ids($this->adviser));
        $this->assertCount(1, $ids($this->coordinator));
    }

    private function activity(string $title, string $date, string $status): \App\Models\ALP\AlpActivity
    {
        return $this->cycle->activities()->create(['title' => $title, 'activity_type' => 'major', 'start_date' => $date, 'end_date' => $date,
            'status' => $status, 'prepared_by' => $this->adviser->id, 'learning_outcomes' => '<p>Think ahead</p>', 'venue' => 'Gym']);
    }

    private function preview(string $type, string $period = '1st Quarter')
    {
        return $this->actingAs($this->adviser)->getJson(route('alp.reports.preview', [$this->cycle->id, 'report_type' => $type, 'period' => $period]));
    }

    public function test_the_accomplishment_table_lists_every_planned_activity_of_the_quarter_except_returned_ones(): void
    {
        foreach (['draft', 'submitted', 'approved', 'completed', 'returned'] as $i => $status) {
            $this->activity($status, '2026-08-1'.$i, $status);
        }
        $this->activity('next quarter', '2026-11-10', 'approved');

        $this->preview('accomplishment')->assertOk()
            ->assertJsonPath('form_code', 'PSHS-00-F-DSA-35-Ver02-Rev0 05/08/2026')
            ->assertJsonPath('activities.0.learning_outcomes', 'Think ahead')
            ->assertJsonPath('existing', null)
            ->assertJsonCount(4, 'activities');
        $this->assertSame(0, AlpReport::count());
    }

    public function test_submitting_needs_a_listed_remark_for_every_activity_but_a_draft_does_not(): void
    {
        $a = $this->activity('A', '2026-08-10', 'approved');
        $b = $this->activity('B', '2026-08-11', 'approved');

        $this->actingAs($this->adviser)->post(route('alp.reports.store', $this->cycle), ['report_type' => 'accomplishment', 'period' => '1st Quarter', 'status' => 'draft'])->assertSessionHasNoErrors();
        $this->store('accomplishment', '1st Quarter', ['data' => ['remarks' => [$a->id => 'Ongoing']]])->assertSessionHasErrors('data.remarks');
        $this->store('accomplishment', '1st Quarter', ['data' => ['remarks' => [$a->id => 'Ongoing', $b->id => 'Great']]])->assertSessionHasErrors("data.remarks.{$b->id}");
        $this->store('accomplishment', '1st Quarter', ['data' => ['remarks' => [$a->id => 'Ongoing', $b->id => 'Cancelled']]])->assertSessionHasNoErrors();

        $this->assertSame(['Ongoing', 'Cancelled'], array_column($this->report()->data['activities'], 'remarks'));
        $this->preview('accomplishment')->assertJsonPath("existing.remarks.{$a->id}", 'Ongoing')->assertJsonPath('existing.locked', false);
    }

    public function test_submitting_with_the_pin_signs_as_adviser_and_tells_the_coordinator(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $this->store('attendance_summary', '1st Semester', ['pin' => '123456'])->assertSessionHasNoErrors();

        $this->assertSame(['adviser'], $this->signedStages($this->report()));
        \Illuminate\Support\Facades\Notification::assertSentTo($this->coordinator, \App\Notifications\RequestStatusNotification::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->acidsa, \App\Notifications\RequestStatusNotification::class);
        $this->sign($this->coordinator, $this->report());
        \Illuminate\Support\Facades\Notification::assertSentTo($this->acidsa, \App\Notifications\RequestStatusNotification::class);
    }

    public function test_a_wrong_pin_saves_nothing(): void
    {
        $this->store('attendance_summary', '1st Semester', ['pin' => '000000'])->assertSessionHasErrors('pin');

        $this->assertSame(0, AlpReport::count());
    }

    public function test_a_report_the_coordinator_signed_or_that_is_approved_cannot_be_overwritten(): void
    {
        $this->store('accomplishment', '1st Quarter', ['pin' => '123456']);
        $report = $this->report();
        $this->sign($this->coordinator, $report);

        $this->store('accomplishment')->assertSessionHasErrors('period');
        $this->sign($this->acidsa, $report);
        $this->store('accomplishment', '1st Quarter', ['status' => 'draft'])->assertSessionHasErrors('period');

        $this->assertSame('approved', $report->fresh()->status);
        $this->preview('accomplishment')->assertJsonPath('existing.locked', true)->assertJsonPath('existing.status', 'approved');
    }
}
