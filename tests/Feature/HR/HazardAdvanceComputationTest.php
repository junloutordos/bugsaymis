<?php

namespace Tests\Feature\HR;

use App\Models\Committee;
use App\Models\HR\DtrRecord;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardSetting;
use App\Models\HR\Holiday;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use App\Models\HR\StudyLeavePeriod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TravelRequest;
use App\Models\User;
use App\Services\HR\HazardAdvanceComparison;
use App\Services\HR\HazardOverviewService;
use App\Services\HR\HazardReportService;
use App\Services\HR\HazardReviewService;
use App\Services\HR\HazardStatementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Advance Hazard Pay: actual DTR up to a cut-off, projection after it, kept apart from the actual. */
class HazardAdvanceComputationTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-12-01';
    private const TO   = '2026-12-31';
    private const CUT  = '2026-12-11';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 09:00:00');
        foreach (['2026-12-08', '2026-12-24', '2026-12-25', '2026-12-30', '2026-12-31'] as $date) {
            Holiday::firstOrCreate(
                ['holiday_date' => $date],
                ['name' => 'Holiday '.$date, 'type' => 'special_non_working', 'is_active' => true],
            );
        }
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active'], $attrs));
    }

    private function employee(array $attrs = []): User
    {
        return $this->user(array_merge([
            'emp_category' => 'Plantilla Non-Teaching',
            'badge_id'     => (string) random_int(1000, 999999),
        ], $attrs));
    }

    private function present(User $user, string $date, array $attrs = []): DtrRecord
    {
        return DtrRecord::create(array_merge([
            'user_id' => $user->id, 'work_date' => $date, 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00', 'hours_worked' => 8,
        ], $attrs));
    }

    /** Present on every working day of Dec 1–11 (8 days: the 8th is a holiday). */
    private function presentToCutOff(User $user): void
    {
        foreach (['01', '02', '03', '04', '07', '09', '10', '11'] as $d) {
            $this->present($user, "2026-12-$d");
        }
    }

    private function leave(User $user, array $dates, array $attrs = []): LeaveApplication
    {
        $type = LeaveType::where('name', 'Vacation Leave')->first()
            ?? LeaveType::factory()->create(['name' => 'Vacation Leave']);

        return LeaveApplication::factory()->create(array_merge([
            'user_id' => $user->id, 'leave_type_id' => $type->id, 'status' => 'approved',
            'date_from' => min($dates), 'date_to' => max($dates), 'dates' => $dates,
            'days_applied' => count($dates), 'approved_at' => now(),
        ], $attrs));
    }

    private function row(User $user, ?string $cutOff = null): array
    {
        $sections = app(HazardReportService::class)->generate(self::FROM, self::TO, true, $cutOff);

        return $sections['non_teaching']->firstWhere('user_id', $user->id);
    }

    private function kinds(array $row): array
    {
        return array_column($row['daily'], 'kind', 'date');
    }

    private function linkCommittee(): User
    {
        $chair = $this->user(['name' => 'Chair Person']);
        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $chair->id]);
        HazardSetting::create(['committee_id' => $committee->id]);

        return $chair;
    }

    private function manager(): User
    {
        $role = Role::create(['name' => 'R_'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hazard.manage'], ['module' => 'HR', 'description' => 'x'])->id);
        $user = $this->user();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    // ── Day rules ───────────────────────────────────────────────────────────

    public function test_actual_report_shows_an_approved_leave_that_has_no_dtr_record_yet(): void
    {
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $this->leave($emp, ['2026-12-21', '2026-12-22', '2026-12-23']);

        $row = $this->row($emp);

        $this->assertStringContainsString('Vacation Leave: December 21, 22 & 23, 2026', $row['remarks']);
        $this->assertSame(11, $row['working_days']);
        $this->assertEquals(8.0, $row['low_days']);
        $this->assertEquals(3.0, $row['days_not_in_campus']);
        $this->assertSame('actual', $row['basis']);
    }

    public function test_advance_projects_unfiled_working_days_as_present(): void
    {
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $this->leave($emp, ['2026-12-21', '2026-12-22', '2026-12-23']);

        $row = $this->row($emp, self::CUT);

        // 23 weekdays less 5 holidays.
        $this->assertSame(18, $row['working_days']);
        $this->assertEquals(7.0, $row['projected_days']);
        $this->assertEquals(15.0, $row['low_days']);
        $this->assertEquals(3.0, $row['days_not_in_campus']);
        $this->assertEquals(0.15, $row['rate']);
        $this->assertSame('advance', $row['basis']);
        $this->assertStringContainsString('Projected', $row['remarks']);
        $kinds = $this->kinds($row);
        $this->assertSame('leave', $kinds['2026-12-21']);
        $this->assertSame('projected', $kinds['2026-12-28']);
        $this->assertArrayNotHasKey('2026-12-24', $kinds);
        $this->assertArrayNotHasKey('2026-12-19', $kinds);
    }

    public function test_an_unfinished_dtr_after_the_cut_off_is_projected_not_scored_zero(): void
    {
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $this->present($emp, '2026-12-14', ['time_out_pm' => null, 'hours_worked' => 0]);

        $row = $this->row($emp, self::CUT);

        $this->assertSame('projected', $this->kinds($row)['2026-12-14']);
        $this->assertEquals(18.0, $row['low_days']);
    }

    public function test_a_past_working_day_without_dtr_is_not_presumed_present(): void
    {
        $emp = $this->employee();
        $this->present($emp, '2026-12-01');

        $row = $this->row($emp, self::CUT);

        $this->assertSame(7, $row['missing_dtr_days']);
        $this->assertSame('missing', $this->kinds($row)['2026-12-02']);
        $this->assertEquals(11.0, $row['low_days']);
        $this->assertStringContainsString('No DTR yet', $row['remarks']);
    }

    public function test_approved_travel_and_full_study_leave_are_not_projected(): void
    {
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        TravelRequest::create([
            'traveler_id' => $emp->id, 'created_by' => $emp->id, 'destination' => 'Manila', 'purpose' => 'Training',
            'start_date' => '2026-12-15', 'end_date' => '2026-12-16', 'status' => 'ocd_approved',
        ]);
        TravelRequest::create([
            'traveler_id' => $emp->id, 'created_by' => $emp->id, 'destination' => 'Davao', 'purpose' => 'Not yet approved',
            'start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'status' => 'submitted',
        ]);
        StudyLeavePeriod::create([
            'user_id' => $emp->id, 'type' => 'full', 'basis' => 'manual',
            'date_from' => '2026-12-28', 'date_to' => '2026-12-29',
        ]);

        $row = $this->row($emp, self::CUT);
        $kinds = $this->kinds($row);

        $this->assertSame('travel', $kinds['2026-12-15']);
        $this->assertSame('projected', $kinds['2026-12-17']);
        $this->assertSame('leave', $kinds['2026-12-28']);
        $this->assertEquals(14.0, $row['low_days']);
    }

    public function test_calendar_day_leave_over_a_weekend_adds_no_working_day(): void
    {
        $emp = $this->employee();
        $this->leave($emp, ['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']);

        $row = $this->row($emp, self::CUT);

        $this->assertSame(18, $row['working_days']);
        $this->assertEquals(2.0, $row['days_not_in_campus'] - $row['missing_dtr_days']);
    }

    public function test_default_cut_off_is_yesterday_within_the_period(): void
    {
        $report = app(HazardReportService::class);

        $this->assertSame('2026-12-13', $report->defaultCutOff(self::FROM, self::TO));
        $this->assertSame('2026-12-31', $report->defaultCutOff('2027-01-01', '2027-01-31'));
        $this->assertSame('2026-11-30', $report->defaultCutOff('2026-11-01', '2026-11-30'));
    }

    // ── Two records per period ──────────────────────────────────────────────

    public function test_the_endorsed_advance_survives_the_january_actual(): void
    {
        $chair = $this->linkCommittee();
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $reviews = app(HazardReviewService::class);

        $advance = $reviews->submit($chair, self::FROM, self::TO, 'advance', self::CUT);
        $reviews->decide($advance->fresh(), $chair, 'endorsed', null);

        Carbon::setTestNow('2027-01-05 09:00:00');
        $this->present($emp, '2026-12-14');
        $actual = $reviews->submit($chair, self::FROM, self::TO);

        $this->assertNotSame($advance->id, $actual->id);
        $this->assertSame(2, HazardPeriodReview::count());
        $kept = $reviews->sections(self::FROM, self::TO, false, 'advance')['non_teaching']->firstWhere('user_id', $emp->id);
        $this->assertEquals(18.0, $kept['low_days']);
        $this->assertSame(self::CUT, $advance->fresh()->cut_off_date->toDateString());
        $now = $reviews->sections(self::FROM, self::TO)['non_teaching']->firstWhere('user_id', $emp->id);
        $this->assertEquals(9.0, $now['low_days']);
    }

    public function test_differences_list_who_changed_from_the_endorsed_advance(): void
    {
        $chair = $this->linkCommittee();
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $comparison = app(HazardAdvanceComparison::class);
        $reviews = app(HazardReviewService::class);
        $actual = fn () => app(HazardReportService::class)->generate(self::FROM, self::TO);

        $this->assertNull($comparison->differences(self::FROM, self::TO, $actual()));

        $advance = $reviews->submit($chair, self::FROM, self::TO, 'advance', self::CUT);
        $reviews->decide($advance->fresh(), $chair, 'endorsed', null);

        $rows = $comparison->differences(self::FROM, self::TO, $actual());

        $this->assertCount(1, $rows);
        $this->assertSame($emp->id, $rows[0]['user_id']);
        $this->assertEquals(18.0, $rows[0]['advance_days']);
        $this->assertEquals(8.0, $rows[0]['actual_days']);
        $this->assertEquals(0.15, $rows[0]['advance_rate']);
        $this->assertEquals(0.12, $rows[0]['actual_rate']);
    }

    public function test_statements_can_be_published_for_both_bases(): void
    {
        $hr = $this->user();
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $statements = app(HazardStatementService::class);

        $advance = $statements->publish($hr, self::FROM, self::TO, null, 'advance', self::CUT);
        $actual = $statements->publish($hr, self::FROM, self::TO);

        $this->assertNotSame($advance->id, $actual->id);
        $this->assertSame('advance', $advance->statements()->first()->snapshot['basis']);
        $this->assertSame(self::CUT, $advance->statements()->first()->snapshot['cut_off']);
        $this->assertSame('actual', $actual->statements()->first()->snapshot['basis']);
    }

    // ── Pages, outputs, warnings ────────────────────────────────────────────

    public function test_the_report_page_is_actual_unless_the_url_asks_for_advance(): void
    {
        $manager = $this->manager();
        $this->employee();

        $this->actingAs($manager)->get(route('hazard.report', ['month' => '2026-12']))
            ->assertInertia(fn ($page) => $page->where('basis', 'actual')->where('cut_off', null));

        $this->actingAs($manager)->get(route('hazard.report', ['month' => '2026-12', 'basis' => 'advance']))
            ->assertInertia(fn ($page) => $page->where('basis', 'advance')->where('cut_off', '2026-12-13'));

        foreach (['hazard.overview', 'hazard.review', 'hazard.feedback', 'hazard.report.pdf', 'hazard.report.excel'] as $name) {
            $this->actingAs($manager)->get(route($name, ['month' => '2026-12', 'basis' => 'advance']))->assertOk();
        }
    }

    public function test_a_malformed_cut_off_in_the_address_falls_back_to_the_default(): void
    {
        $this->actingAs($this->manager())
            ->get(route('hazard.report', ['month' => '2026-12', 'basis' => 'advance', 'cut_off' => 'soon']))
            ->assertInertia(fn ($page) => $page->where('cut_off', '2026-12-13'));
    }

    public function test_remarks_stay_editable_on_actual_while_the_advance_is_endorsed(): void
    {
        $chair = $this->linkCommittee();
        $manager = $this->manager();
        $emp = $this->employee();
        app(HazardReviewService::class)->submit($chair, self::FROM, self::TO, 'advance', self::CUT);
        $payload = ['period_from' => self::FROM, 'period_to' => self::TO, 'note' => 'January note'];

        $this->actingAs($manager)->post(route('hazard.note', $emp), $payload)->assertSessionHas('success');
        $this->actingAs($manager)->post(route('hazard.note', $emp), $payload + ['basis' => 'advance'])->assertSessionHas('error');
    }

    public function test_pdf_and_excel_say_it_is_an_advance_computation(): void
    {
        $emp = $this->employee();
        $this->presentToCutOff($emp);
        $sections = app(HazardReportService::class)->generate(self::FROM, self::TO, true, self::CUT);

        $html = view('hr.dtr.hazard-report-pdf', [
            'sections' => $sections, 'date_from' => self::FROM, 'date_to' => self::TO, 'committee' => collect(),
            'review' => ['status' => 'draft'], 'ocd' => ['name' => null, 'position' => 'Campus Director'],
            'basis' => 'advance', 'cut_off' => self::CUT, 'differences' => null,
        ])->render();

        $this->assertStringContainsString('Advance Computation', $html);
        $this->assertStringContainsString('December 11, 2026', $html);

        $sheet = new \App\Exports\HazardReportSheet('Non-Teaching', $sections['non_teaching'], self::FROM, self::TO, self::CUT);
        $this->assertContains('Actual Days', $sheet->headings()[3]);
        $this->assertContains('Projected Days', $sheet->headings()[3]);
    }

    public function test_advance_overview_warns_about_pending_and_changed_leaves(): void
    {
        $chair = $this->linkCommittee();
        $emp = $this->employee();
        $this->leave($emp, ['2026-12-21'], ['status' => 'pending', 'approved_at' => null]);
        $check = fn () => collect(app(HazardOverviewService::class)->build(self::FROM, self::TO, 'advance', self::CUT)['readiness'])->keyBy('key');

        $this->assertSame(1, $check()['leave_pending']['count']);
        $this->assertSame(8, $check()['missing_dtr']['count']);

        app(HazardReviewService::class)->submit($chair, self::FROM, self::TO, 'advance', self::CUT);
        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->leave($emp, ['2026-12-22']);

        $this->assertSame(1, $check()['leave_changed']['count']);
    }
}
