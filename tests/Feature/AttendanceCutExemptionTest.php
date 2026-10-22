<?php

namespace Tests\Feature;

use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class AttendanceCutExemptionTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private function manager(): User
    {
        return $this->userWithPermissions(['academic-calendar.manage']);
    }

    public function test_manager_adds_an_activity_day_and_it_records_who_added_it(): void
    {
        $user = $this->manager();

        $this->actingAs($user)->post(route('academic-calendar.exemptions.store'), [
            'date' => '2026-08-18', 'grade_level' => 8, 'reason' => 'Buwan ng Wika program',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_cut_exemptions', [
            'date' => '2026-08-18', 'grade_level' => 8, 'reason' => 'Buwan ng Wika program', 'created_by' => $user->id,
        ]);
    }

    public function test_campus_wide_is_stored_with_a_null_grade(): void
    {
        $this->actingAs($this->manager())->post(route('academic-calendar.exemptions.store'), [
            'date' => '2026-09-15', 'grade_level' => null, 'reason' => 'Sports fest',
        ])->assertSessionHasNoErrors();

        $this->assertNull(AttendanceCutExemption::firstOrFail()->grade_level);
    }

    public function test_a_reason_is_required_and_the_grade_must_be_7_to_12(): void
    {
        $this->actingAs($this->manager())->post(route('academic-calendar.exemptions.store'), [
            'date' => '2026-08-18', 'grade_level' => 13, 'reason' => '',
        ])->assertSessionHasErrors(['reason', 'grade_level']);

        $this->assertSame(0, AttendanceCutExemption::count());
    }

    public function test_manager_removes_an_activity_day(): void
    {
        $user = $this->manager();
        $ex = AttendanceCutExemption::create(['date' => '2026-08-18', 'grade_level' => null, 'reason' => 'x', 'created_by' => $user->id]);

        $this->actingAs($user)->delete(route('academic-calendar.exemptions.destroy', $ex->id))->assertSessionHasNoErrors();

        $this->assertSame(0, AttendanceCutExemption::count());
    }

    public function test_without_the_calendar_permission_both_actions_are_forbidden(): void
    {
        $other = $this->userWithPermissions(['meetings.record']);
        $ex = AttendanceCutExemption::create(['date' => '2026-08-18', 'grade_level' => null, 'reason' => 'x', 'created_by' => $other->id]);

        $this->actingAs($other)->post(route('academic-calendar.exemptions.store'), ['date' => '2026-08-19', 'reason' => 'y'])->assertForbidden();
        $this->actingAs($other)->delete(route('academic-calendar.exemptions.destroy', $ex->id))->assertForbidden();

        $this->assertSame(1, AttendanceCutExemption::count());
    }

    public function test_calendar_page_lists_the_selected_years_activity_days_only(): void
    {
        $user = $this->manager();
        AttendanceCutExemption::create(['date' => '2026-08-18', 'grade_level' => 8, 'reason' => 'in year', 'created_by' => $user->id]);
        AttendanceCutExemption::create(['date' => '2025-08-18', 'grade_level' => null, 'reason' => 'other year', 'created_by' => $user->id]);

        $this->actingAs($user)->get(route('academic-calendar.index', ['year' => 2026]))
            ->assertInertia(fn ($page) => $page->component('SchoolCalendar/Index')
                ->has('exemptions', 1)
                ->where('exemptions.0.reason', 'in year')
                ->where('exemptions.0.date', '2026-08-18'));
    }
}
