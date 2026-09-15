<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\Office;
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
        $user = User::factory()->create(['status' => 'active']);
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
        $user = User::factory()->create(['status' => 'active']);
        $today = now()->toDateString();

        $result = $this->service->buildRoster(null, $today);

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('not_yet_recorded', $row['status']);
    }

    public function test_past_date_with_no_dtr_record_shows_absent(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('absent', $row['status']);
    }

    public function test_division_filter_restricts_roster_to_that_division(): void
    {
        $divisionA = Division::create(['division_name' => 'Division A', 'status' => 'active']);
        $divisionB = Division::create(['division_name' => 'Division B', 'status' => 'active']);

        $userA = User::factory()->create(['status' => 'active', 'division_id' => $divisionA->id]);
        $userB = User::factory()->create(['status' => 'active', 'division_id' => $divisionB->id]);

        $result = $this->service->buildRoster($divisionA->id, '2026-01-05');

        $ids = collect($result['roster'])->pluck('user_id');
        $this->assertTrue($ids->contains($userA->id));
        $this->assertFalse($ids->contains($userB->id));
    }

    public function test_legacy_office_string_attribute_does_not_break_office_name_lookup(): void
    {
        // users.office is a legacy free-text string column that shadows the
        // office() BelongsTo relation on magic property access — accessing
        // $user->office returns this raw string, not the related Office
        // model, so `$user->office?->name` throws "Attempt to read property
        // on string" whenever this column is non-null (a real production
        // 500 — see feedback_laravel_gotchas memory / SOS module incident).
        $office = Office::create(['name' => 'Registrar Office']);
        $user = User::factory()->create(['status' => 'active', 'office_id' => $office->id]);
        $user->forceFill(['office' => 'Some Legacy Free-Text Office Name'])->save();

        $result = $this->service->buildRoster(null, '2026-01-05');

        $row = collect($result['roster'])->firstWhere('user_id', $user->id);
        $this->assertSame('Registrar Office', $row['office']);
    }

    public function test_summary_counts_match_roster_statuses(): void
    {
        $u1 = User::factory()->create(['status' => 'active']);
        $u2 = User::factory()->create(['status' => 'active']);

        DtrRecord::create(['user_id' => $u1->id, 'work_date' => '2026-01-05', 'attendance_status' => 'present', 'late_minutes' => 0]);
        DtrRecord::create(['user_id' => $u2->id, 'work_date' => '2026-01-05', 'attendance_status' => 'on_leave', 'late_minutes' => 0]);

        $result = $this->service->buildRoster(null, '2026-01-05');

        $this->assertSame(1, $result['summary']['present']);
        $this->assertSame(1, $result['summary']['on_leave']);
        $this->assertSame(0, $result['summary']['absent']);
    }
}
