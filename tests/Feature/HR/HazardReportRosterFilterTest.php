<?php

namespace Tests\Feature\HR;

use App\Models\User;
use App\Services\HR\HazardReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SWR-2026-0035 — office/secondary accounts (no biometric badge) and faculty
 * tagged on study leave must not appear in the Hazard Report roster.
 */
class HazardReportRosterFilterTest extends TestCase
{
    use RefreshDatabase;

    private function rosterIds(): array
    {
        $report = app(HazardReportService::class)->generate('2026-07-01', '2026-07-31');

        return $report['teaching']->merge($report['non_teaching'])->pluck('user_id')->all();
    }

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'emp_category' => 'Plantilla Teaching',
            'status'       => 'active',
            'badge_id'     => (string) random_int(1000, 99999),
        ], $attrs));
    }

    public function test_user_with_badge_is_included(): void
    {
        $user = $this->employee();

        $this->assertContains($user->id, $this->rosterIds());
    }

    public function test_user_without_badge_is_excluded(): void
    {
        $user = $this->employee(['badge_id' => null]);

        $this->assertNotContains($user->id, $this->rosterIds());
    }

    public function test_user_with_empty_badge_is_excluded(): void
    {
        $user = $this->employee(['badge_id' => '']);

        $this->assertNotContains($user->id, $this->rosterIds());
    }

    public function test_user_with_placeholder_zero_badge_is_excluded(): void
    {
        $user = $this->employee(['badge_id' => '0']);

        $this->assertNotContains($user->id, $this->rosterIds());
    }

    public function test_user_on_study_leave_is_excluded(): void
    {
        $user = $this->employee(['on_study_leave' => true]);

        $this->assertNotContains($user->id, $this->rosterIds());
    }

    public function test_user_not_on_study_leave_is_included(): void
    {
        $user = $this->employee(['on_study_leave' => false]);

        $this->assertContains($user->id, $this->rosterIds());
    }

    public function test_non_teaching_without_badge_is_excluded_too(): void
    {
        $user = $this->employee(['emp_category' => 'Plantilla Non-Teaching', 'badge_id' => null]);

        $this->assertNotContains($user->id, $this->rosterIds());
    }
}
