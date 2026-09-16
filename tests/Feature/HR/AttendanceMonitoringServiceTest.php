<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\User;
use App\Services\HR\AttendanceMonitoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceMonitoringServiceTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceMonitoringService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(AttendanceMonitoringService::class);
    }

    public function test_employee_with_dtr_record_shows_its_attendance_status(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1001']);
        DtrRecord::create([
            'user_id'           => $user->id,
            'work_date'         => '2026-01-05',
            'attendance_status' => 'present',
            'late_minutes'      => 0,
        ]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('present', $row['status']);
        $this->assertSame('Present', $row['status_label']);
    }

    public function test_today_with_no_dtr_record_shows_not_yet_recorded(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1002']);
        $today = now()->toDateString();

        $result = $this->service->buildRoster(null, $today);

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('not_yet_recorded', $row['status']);
    }

    public function test_past_date_with_no_dtr_record_shows_absent(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1003']);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('absent', $row['status']);
    }

    public function test_division_filter_restricts_roster_to_that_division(): void
    {
        $divisionA = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $divisionB = Division::create(['division_name' => 'Division B', 'status' => 'active']);

        $userA = User::factory()->create(['status' => 'active', 'division_id' => $divisionA->id, 'badge_id' => '1004']);
        $userB = User::factory()->create(['status' => 'active', 'division_id' => $divisionB->id, 'badge_id' => '1005']);

        $result = $this->service->buildRoster($divisionA->id, '2026-01-05');

        $ids = collect($result['roster'])->pluck('user_id');
        $this->assertTrue($ids->contains($userA->id));
        $this->assertFalse($ids->contains($userB->id));
    }

    public function test_legacy_office_string_attribute_does_not_break_roster_building(): void
    {
        // users.office is a legacy free-text string column that shadows the
        // office() BelongsTo relation on magic property access — this
        // service must never touch $user->office at all (office is not
        // displayed in this module), so a populated legacy value must not
        // cause any error (regression guard for the office-shadowing 500 —
        // see feedback_laravel_gotchas memory / SOS module incident).
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1006']);
        $user->forceFill(['office' => 'Some Legacy Free-Text Office Name'])->save();

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertNotNull($row);
    }

    public function test_roster_row_includes_badge_id_for_search(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '4711']);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('4711', $row['badge_id']);
    }

    public function test_employee_without_badge_id_is_excluded_from_roster(): void
    {
        $withBadge = User::factory()->create(['status' => 'active', 'badge_id' => '5001']);
        $withoutBadge = User::factory()->create(['status' => 'active', 'badge_id' => null]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $ids = collect($result['roster'])->pluck('user_id');
        $this->assertTrue($ids->contains($withBadge->id));
        $this->assertFalse($ids->contains($withoutBadge->id));
    }

    public function test_punch_source_reflects_dtr_record_source(): void
    {
        $biometricUser = User::factory()->create(['status' => 'active', 'badge_id' => '1007']);
        $onlinePunchUser = User::factory()->create(['status' => 'active', 'badge_id' => '1008']);
        $wfhUser = User::factory()->create(['status' => 'active', 'badge_id' => '1009']);

        DtrRecord::create(['user_id' => $biometricUser->id, 'work_date' => '2026-01-05', 'attendance_status' => 'present', 'source' => 'biometric', 'late_minutes' => 0]);
        DtrRecord::create(['user_id' => $onlinePunchUser->id, 'work_date' => '2026-01-05', 'attendance_status' => 'present', 'source' => 'online_punch', 'late_minutes' => 0]);
        DtrRecord::create(['user_id' => $wfhUser->id, 'work_date' => '2026-01-05', 'attendance_status' => 'wfh', 'source' => 'wfh', 'late_minutes' => 0]);

        $result = $this->service->buildRoster(null, '2026-01-05');
        $rows = collect($result['roster']);

        $this->assertSame('biometric', $rows->firstWhere('user_id', $biometricUser->id)['punch_source']);
        $this->assertSame('online_punch', $rows->firstWhere('user_id', $onlinePunchUser->id)['punch_source']);
        $this->assertSame('wfh', $rows->firstWhere('user_id', $wfhUser->id)['punch_source']);
    }

    public function test_punch_source_is_manual_when_record_was_manually_edited_regardless_of_underlying_source(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1010']);
        DtrRecord::create([
            'user_id'              => $user->id,
            'work_date'            => '2026-01-05',
            'attendance_status'    => 'present',
            'source'               => 'biometric',
            'time_manually_edited' => true,
            'late_minutes'         => 0,
        ]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('manual', $row['punch_source']);
    }

    public function test_punch_source_falls_back_to_original_source_when_manual_edit_was_made_by_administrator(): void
    {
        $user = User::factory()->create(['status' => 'active', 'badge_id' => '1013']);
        DtrRecord::create([
            'user_id'                  => $user->id,
            'work_date'                => '2026-01-05',
            'attendance_status'        => 'present',
            'source'                   => 'biometric',
            'time_manually_edited'     => true,
            'manually_edited_by_admin' => true,
            'late_minutes'             => 0,
        ]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('biometric', $row['punch_source']);
    }

    public function test_summary_counts_match_roster_statuses(): void
    {
        $u1 = User::factory()->create(['status' => 'active', 'badge_id' => '1011']);
        $u2 = User::factory()->create(['status' => 'active', 'badge_id' => '1012']);

        DtrRecord::create(['user_id' => $u1->id, 'work_date' => '2026-01-05', 'attendance_status' => 'present', 'late_minutes' => 0]);
        DtrRecord::create(['user_id' => $u2->id, 'work_date' => '2026-01-05', 'attendance_status' => 'on_leave', 'late_minutes' => 0]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $this->assertSame(1, $result['summary']['present']);
        $this->assertSame(1, $result['summary']['on_leave']);
        $this->assertSame(0, $result['summary']['absent']);
    }
}
