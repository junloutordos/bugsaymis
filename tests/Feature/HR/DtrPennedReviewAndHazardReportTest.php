<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\EmployeeSchedule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\HR\HazardReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers two related additions:
 * - DtrRecordController::approvePenned()/unlockPenned() — the HR review
 *   actions on employee-submitted "penned" DTR entries.
 * - HazardReportService — Hazard Actual Exposure day classification, the
 *   basis for Hazard Pay. An unreviewed penned day must not count, which is
 *   what makes approvePenned() consequential rather than just a status flag.
 */
class DtrPennedReviewAndHazardReportTest extends TestCase
{
    use RefreshDatabase;

    private function hrManager(): User
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.dtr.manage'],
            ['module' => 'DTR', 'description' => 'Manage DTR'],
        );
        $role = Role::create(['name' => 'HRDtrManager_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    // ── approvePenned() / unlockPenned() ────────────────────────────────────

    public function test_approve_penned_marks_submitted_records_reviewed(): void
    {
        $hr = $this->hrManager();
        $employee = User::factory()->create(['emp_category' => 'Plantilla Teaching']);

        $record = DtrRecord::create([
            'user_id'             => $employee->id,
            'work_date'           => '2026-07-01',
            'hours_worked'        => 8,
            'attendance_status'   => 'present',
            'penned_submitted_at' => now(),
            'penned_submitted_by' => $employee->id,
        ]);

        $this->actingAs($hr)
            ->post(route('hr.dtr.approve-penned', $employee->id), ['month' => '2026-07'])
            ->assertRedirect();

        $record->refresh();
        $this->assertNotNull($record->penned_reviewed_at);
        $this->assertSame($hr->id, $record->penned_reviewed_by);
    }

    public function test_approve_penned_ignores_records_not_submitted(): void
    {
        $hr = $this->hrManager();
        $employee = User::factory()->create(['emp_category' => 'Plantilla Teaching']);

        $record = DtrRecord::create([
            'user_id'           => $employee->id,
            'work_date'         => '2026-07-01',
            'hours_worked'      => 8,
            'attendance_status' => 'present',
        ]);

        $this->actingAs($hr)
            ->post(route('hr.dtr.approve-penned', $employee->id), ['month' => '2026-07']);

        $this->assertNull($record->refresh()->penned_reviewed_at);
    }

    public function test_unlock_penned_clears_any_prior_review(): void
    {
        $hr = $this->hrManager();
        $employee = User::factory()->create(['emp_category' => 'Plantilla Teaching']);

        $record = DtrRecord::create([
            'user_id'             => $employee->id,
            'work_date'           => '2026-07-01',
            'hours_worked'        => 8,
            'attendance_status'   => 'present',
            'penned_submitted_at' => now(),
            'penned_submitted_by' => $employee->id,
            'penned_reviewed_at'  => now(),
            'penned_reviewed_by'  => $hr->id,
        ]);

        $this->actingAs($hr)
            ->post(route('hr.dtr.unlock-penned', $employee->id), ['month' => '2026-07']);

        $record->refresh();
        $this->assertNull($record->penned_submitted_at);
        $this->assertNull($record->penned_reviewed_at);
        $this->assertNull($record->penned_reviewed_by);
    }

    // ── HazardReportService classification ──────────────────────────────────

    private function plantillaUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'emp_category' => 'Plantilla Non-Teaching',
            'status'       => 'active',
            'badge_id'     => (string) random_int(1000, 999999),
        ], $attrs));
    }

    /** Official time 07:30–16:30, lunch 12:00–13:00, Mon–Fri. */
    private function officialTime(User $user): EmployeeSchedule
    {
        $day = ['time_in' => '07:30', 'time_out' => '16:30', 'lunch_start' => '12:00', 'lunch_end' => '13:00'];

        return EmployeeSchedule::create([
            'user_id'         => $user->id,
            'name'            => 'Regular',
            'work_days'       => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            'daily_schedules' => array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $day),
            'status'          => 'approved',
            'effective_date'  => '2026-01-01',
        ]);
    }

    private function gatepass(User $user, string $date, string $out, string $in, string $status = 'OCD Approved'): void
    {
        DB::table('gatepass')->insert([
            'controlno'          => 'GP-'.uniqid(),
            'badgeNumber'        => (int) $user->badge_id,
            'gatepass_type'      => 'Personal',
            'gatepass_timeout'   => $out,
            'gatepass_timein'    => $in,
            'gatepass_date'      => $date,
            'destination'        => 'Town',
            'purpose'            => 'Errand',
            'date_time_approved' => '',
            'actual_timeout'     => $out,
            'actual_timein'      => $in,
            'time_consumed'      => '',
            'status'             => $status,
        ]);
    }

    /** A Wednesday DTR day with the given punches (2026-07-01). */
    private function punchDay(User $user, array $attrs): DtrRecord
    {
        return DtrRecord::create(array_merge([
            'user_id' => $user->id, 'work_date' => '2026-07-01',
            'attendance_status' => 'present', 'day_type' => 'regular',
        ], $attrs));
    }

    private function hazardRow(User $user): ?array
    {
        $report = app(HazardReportService::class)->generate('2026-07-01', '2026-07-31');

        return $report['non_teaching']->merge($report['teaching'])->firstWhere('user_id', $user->id);
    }

    private function exposure(User $user): float
    {
        return (float) $this->hazardRow($user)['low_days'];
    }

    public function test_six_or_more_hours_in_campus_counts_as_a_full_day(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // 07:30–14:30 less the 1-hour lunch = exactly 6h.
        $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_pm' => '14:30:00', 'hours_worked' => 6]);

        $this->assertEquals(1.0, $this->exposure($user));
    }

    public function test_four_to_under_six_hours_in_campus_counts_as_half_day(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // 07:30–14:29 less lunch = 5h 59m.
        $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_pm' => '14:29:00', 'hours_worked' => 5.98]);

        $this->assertEquals(0.5, $this->exposure($user));
    }

    public function test_under_four_hours_in_campus_is_not_counted(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // 07:30–11:29 = 3h 59m.
        $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_am' => '11:29:00', 'hours_worked' => 3.98]);

        $row = $this->hazardRow($user);
        $this->assertEquals(0, $row['low_days']);
        $this->assertStringContainsString('Less than 4 hours in campus: Jul 1 (3h 59m)', $row['remarks']);
    }

    public function test_early_arrival_and_overtime_are_not_counted(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // In at 05:00, out at 12:00: seven hours on the clock, but only
        // 07:30–12:00 (4h 30m) falls inside the official time.
        $this->punchDay($user, ['time_in_am' => '05:00:00', 'time_out_am' => '12:00:00', 'hours_worked' => 7]);

        $row = $this->hazardRow($user);
        $this->assertEquals(0.5, $row['low_days']);
        $this->assertStringContainsString('4 to <6 hours in campus: Jul 1 (4h 30m)', $row['remarks']);
    }

    public function test_in_campus_time_is_capped_at_eight_hours(): void
    {
        $user = $this->plantillaUser(); // no schedule on file → nothing to clip against
        $this->punchDay($user, ['time_in_am' => '05:00:00', 'time_out_pm' => '20:00:00', 'hours_worked' => 14]);

        $daily = app(HazardReportService::class)->dailyBreakdown($user, '2026-07-01', '2026-07-31');

        $this->assertSame(480, $daily[0]['minutes']);
        $this->assertEquals(1.0, $daily[0]['credit']);
    }

    public function test_gatepass_time_outside_is_subtracted_once(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // In 06:47, out 17:14, outside 14:30–16:00. In campus within official
        // time: 07:30–12:00 + 13:00–14:30 + 16:00–16:30 = 6h 30m → full day.
        // (The old report took the gate pass off the already-net DTR hours a
        // second time and landed on a half day.)
        $this->punchDay($user, [
            'time_in_am' => '06:47:00', 'time_out_pm' => '17:14:00',
            'hours_worked' => 7.95, 'gatepass_deduction_minutes' => 90,
        ]);
        $this->gatepass($user, '2026-07-01', '14:30', '16:00');

        $row = $this->hazardRow($user);
        $this->assertEquals(1.0, $row['low_days']);
        $this->assertSame(1, $row['gatepass_days']);
        $this->assertStringContainsString(
            'Gatepass Jul 1: out 2:30 PM, in 4:00 PM — in campus 6h 30m (1 day)',
            $row['remarks']
        );
    }

    public function test_gatepass_spanning_lunch_does_not_lose_the_lunch_hour_twice(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // Outside 09:28–13:36. In campus: 07:30–09:28 + 13:36–16:30 = 4h 52m.
        $this->punchDay($user, ['time_in_am' => '07:24:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 3.97]);
        $this->gatepass($user, '2026-07-01', '09:28', '13:36');

        $row = $this->hazardRow($user);
        $this->assertEquals(0.5, $row['low_days']);
        $this->assertStringContainsString('out 9:28 AM, in 1:36 PM — in campus 4h 52m (0.5 day)', $row['remarks']);
    }

    public function test_unapproved_gatepass_is_ignored(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8]);
        $this->gatepass($user, '2026-07-01', '08:00', '15:00', 'Division Approved');

        $row = $this->hazardRow($user);
        $this->assertEquals(1.0, $row['low_days']);
        $this->assertStringNotContainsString('Gatepass', $row['remarks']);
    }

    public function test_days_not_in_campus_is_working_days_less_exposure(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8]);
        $this->punchDay($user, ['work_date' => '2026-07-02', 'time_in_am' => '07:30:00', 'time_out_am' => '12:00:00', 'hours_worked' => 4.5]);
        $this->punchDay($user, ['work_date' => '2026-07-03', 'attendance_status' => 'absent', 'hours_worked' => 0]);
        $this->punchDay($user, ['work_date' => '2026-07-06', 'attendance_status' => 'wfh', 'hours_worked' => 8,
            'time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00']);

        $row = $this->hazardRow($user);
        $this->assertSame(4, $row['working_days']);
        $this->assertEquals(1.5, $row['low_days']);
        $this->assertEquals(2.5, $row['days_not_in_campus']);
    }

    public function test_wfh_day_never_counts_even_with_full_hours(): void
    {
        $user = $this->plantillaUser();
        $this->punchDay($user, ['attendance_status' => 'wfh', 'hours_worked' => 8,
            'time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00']);

        $this->assertEquals(0, $this->exposure($user));
    }

    public function test_official_travel_day_never_counts(): void
    {
        $user = $this->plantillaUser();
        $this->punchDay($user, ['hours_worked' => 8, 'is_travel' => true,
            'time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00']);

        $this->assertEquals(0, $this->exposure($user));
    }

    public function test_unreviewed_penned_day_is_not_counted_even_with_full_hours(): void
    {
        $user = $this->plantillaUser();
        $this->punchDay($user, ['hours_worked' => 8,
            'penned_time_in_am' => '08:00:00', 'penned_time_out_pm' => '17:00:00', 'penned_submitted_at' => now()]);

        $this->assertEquals(0, $this->exposure($user));
    }

    public function test_unreviewed_penned_lunch_gap_still_counts_when_verified_punches_clear_threshold(): void
    {
        // Real biometric punches: 07:41 in, 17:00 out (no AM-out/PM-in
        // punch — self-declared as a 1-minute lunch gap, unreviewed). The
        // verified span alone (minus the default 60-min lunch deduction)
        // is well past the full-day threshold, so this must still count.
        $user = $this->plantillaUser();
        $this->punchDay($user, [
            'time_in_am' => '07:41:00', 'time_out_pm' => '17:00:00', 'hours_worked' => 9.30,
            'penned_time_out_am' => '12:01:00', 'penned_time_in_pm' => '12:02:00',
        ]);

        $this->assertEquals(1.0, $this->exposure($user));
    }

    public function test_unreviewed_penned_day_stays_excluded_when_verified_punches_dont_clear_threshold(): void
    {
        // Only a 2-hour verified AM session; the rest of the day is
        // self-declared and unreviewed — verified-only hours (2h) don't
        // clear even the half-day threshold, so it must stay excluded.
        $user = $this->plantillaUser();
        $this->punchDay($user, [
            'time_in_am' => '07:41:00', 'time_out_am' => '09:41:00', 'hours_worked' => 8,
            'penned_time_in_pm' => '13:00:00', 'penned_time_out_pm' => '17:00:00',
            'penned_submitted_at' => now(),
        ]);

        $this->assertEquals(0, $this->exposure($user));
    }

    public function test_hr_reviewed_penned_day_counts_normally(): void
    {
        $user = $this->plantillaUser();
        $hr = $this->hrManager();
        $this->punchDay($user, ['hours_worked' => 8,
            'penned_time_in_am' => '08:00:00', 'penned_time_out_pm' => '17:00:00', 'penned_submitted_at' => now(),
            'penned_reviewed_at' => now(), 'penned_reviewed_by' => $hr->id]);

        $this->assertEquals(1.0, $this->exposure($user));
    }

    public function test_non_plantilla_employees_are_excluded_from_the_roster(): void
    {
        $cos = $this->plantillaUser(['emp_category' => 'COS Non Teaching']);
        $this->punchDay($cos, ['hours_worked' => 8, 'time_in_am' => '08:00:00', 'time_out_pm' => '17:00:00']);

        $this->assertNull($this->hazardRow($cos));
    }

    public function test_roster_is_sorted_alphabetically_by_name(): void
    {
        $this->plantillaUser(['name' => 'Zamora, Anna']);
        $this->plantillaUser(['name' => 'Alonzo, Ben']);

        $names = app(HazardReportService::class)->generate('2026-07-01', '2026-07-31')['non_teaching']->pluck('name')->all();

        $this->assertSame($names, collect($names)->sort()->values()->all());
    }

    // ── DTR gate-pass deduction ─────────────────────────────────────────────

    public function test_dtr_gatepass_deduction_excludes_lunch_and_time_outside_official_hours(): void
    {
        $user = $this->plantillaUser();
        $this->officialTime($user);
        // Pass 09:28–13:36 spans the 12:00–13:00 lunch → 248 − 60 = 188 min.
        $spanning = $this->punchDay($user, ['time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00']);
        $this->gatepass($user, '2026-07-01', '09:28', '13:36');
        // Pass 15:30–17:30 runs past the 16:30 time-out → only 60 min count.
        $late = $this->punchDay($user, ['work_date' => '2026-07-02', 'time_in_am' => '07:30:00', 'time_out_pm' => '17:30:00']);
        $this->gatepass($user, '2026-07-02', '15:30', '17:30');

        $dtr = app(DTRService::class);
        $dtr->recompute($spanning->fresh());
        $dtr->recompute($late->fresh());

        $spanning->refresh();
        $this->assertEquals(188, $spanning->gatepass_deduction_minutes);
        $this->assertEquals(4.87, $spanning->hours_worked); // 8h − 3h 08m
        $this->assertEquals(60, $late->refresh()->gatepass_deduction_minutes);
    }

    // ── Daily breakdown endpoint ────────────────────────────────────────────

    public function test_daily_breakdown_endpoint_returns_the_days_basis(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.dtr.view'],
            ['module' => 'DTR', 'description' => 'View DTR'],
        );
        $role = Role::create(['name' => 'HRDtrViewer_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role->id);

        $user = $this->plantillaUser();
        $this->officialTime($user);
        $this->punchDay($user, ['time_in_am' => '07:24:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 3.97]);
        $this->gatepass($user, '2026-07-01', '09:28', '13:36');

        $this->actingAs($viewer->fresh())
            ->getJson(route('hr.dtr.hazard-report.daily', ['user' => $user->id, 'date_from' => '2026-07-01', 'date_to' => '2026-07-31']))
            ->assertOk()
            ->assertJsonPath('0.official_time', '7:30 AM – 4:30 PM')
            ->assertJsonPath('0.gatepasses.0', '9:28 AM – 1:36 PM')
            ->assertJsonPath('0.in_campus', '4h 52m')
            ->assertJsonPath('0.credit', 0.5);

        $this->actingAs(User::factory()->create())
            ->getJson(route('hr.dtr.hazard-report.daily', $user->id))
            ->assertForbidden();
    }

    // ── Excel download (SWR-2026-0015) ──────────────────────────────────────

    public function test_hazard_report_excel_downloads_for_dtr_viewers(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'hr.dtr.view'],
            ['module' => 'DTR', 'description' => 'View DTR'],
        );
        $role = Role::create(['name' => 'HRDtrViewer_' . uniqid()]);
        $role->permissions()->attach($permission->id);
        $viewer = User::factory()->create();
        $viewer->roles()->attach($role->id);

        $response = $this->actingAs($viewer->fresh())
            ->get(route('hr.dtr.hazard-report.excel', ['date_from' => '2026-07-01', 'date_to' => '2026-07-31']));

        $response->assertOk();
        $this->assertStringContainsString(
            'Hazard_Report_2026-07-01_to_2026-07-31.xlsx',
            $response->headers->get('content-disposition'),
        );
    }

    public function test_hazard_report_excel_forbidden_without_dtr_view(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('hr.dtr.hazard-report.excel'))
            ->assertForbidden();
    }
}
