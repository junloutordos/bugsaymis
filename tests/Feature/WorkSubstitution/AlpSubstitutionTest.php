<?php

namespace Tests\Feature\WorkSubstitution;

use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpSession;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Services\WorkSubstitution\WorkSubstitutionPlanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SWR-2026-0080 — an ALP adviser's session can be put in the Work Substitution Plan. An ALP has no
 * class schedule: it meets in the campus Wednesday ALP window, or on a date with a logged session.
 */
class AlpSubstitutionTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;
    use RefreshDatabase;

    private const MONDAY = '2026-10-12';

    private const WEDNESDAY = '2026-10-14';

    private SchoolYear $sy;
    private User $teacher;
    private User $substitute;
    private User $head;
    private User $coordinator;
    private AlpProgramCycle $robotics;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::MONDAY.' 08:00:00');

        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);

        $this->head = User::factory()->create(['emp_category' => 'Plantilla Teaching']);
        $office = Office::create(['name' => 'Science Unit '.uniqid(), 'unit_head' => $this->head->id]);

        $permission = Permission::firstOrCreate(['name' => 'wsp.file'], ['module' => 'Work Substitution', 'description' => 'wsp.file']);
        $role = Role::create(['name' => 'WSP ALP '.uniqid()]);
        $role->permissions()->attach($permission);
        $this->teacher = User::factory()->create(['name' => 'Garcia, Kenneth', 'emp_category' => 'Plantilla Teaching', 'office_id' => $office->id, 'email_verified_at' => now()]);
        $this->teacher->roles()->attach($role);

        $this->substitute = User::factory()->create(['name' => 'Payao, Loida', 'emp_category' => 'Plantilla Teaching']);
        $this->coordinator = User::factory()->create(['name' => 'Bohol, Ana', 'emp_category' => 'Plantilla Teaching', 'email_verified_at' => now()]);

        $this->robotics = $this->makeAlp('Robotics', $this->teacher);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_my_alp_is_offered_on_a_wednesday_in_the_alp_window(): void
    {
        $this->candidates(self::WEDNESDAY)
            ->assertJsonCount(1, 'periods')
            ->assertJsonPath('periods.0.alp_program_cycle_id', $this->robotics->id)
            ->assertJsonPath('periods.0.class_schedule_id', null)
            ->assertJsonPath('periods.0.section_label', 'ALP – Robotics')
            ->assertJsonPath('periods.0.start_time', '15:10')
            ->assertJsonPath('periods.0.end_time', '17:00');
    }

    public function test_alp_is_not_offered_on_other_days_or_outside_the_absence_window(): void
    {
        $this->candidates(self::MONDAY)->assertJsonCount(0, 'periods');
        $this->candidates(self::WEDNESDAY, '08:00', '12:00')->assertJsonCount(0, 'periods');
    }

    public function test_a_logged_session_offers_the_alp_on_any_day_with_its_own_time_and_venue(): void
    {
        AlpSession::create(['alp_program_cycle_id' => $this->robotics->id, 'session_date' => self::MONDAY, 'start_time' => '13:00', 'end_time' => '15:00', 'venue' => 'Robotics Lab']);

        $this->candidates(self::MONDAY)
            ->assertJsonCount(1, 'periods')
            ->assertJsonPath('periods.0.start_time', '13:00')
            ->assertJsonPath('periods.0.end_time', '15:00')
            ->assertJsonPath('periods.0.room_label', 'Robotics Lab');
    }

    public function test_saved_alp_row_keeps_the_teachers_time_and_venue_but_takes_the_name_from_the_program(): void
    {
        $plan = $this->save(['start_time' => '14:30', 'end_time' => '16:30', 'room_label' => 'Room 204', 'section_label' => 'something else']);

        $row = $plan->periods->first();
        $this->assertSame($this->robotics->id, $row->alp_program_cycle_id);
        $this->assertNull($row->class_schedule_id);
        $this->assertSame('ALP – Robotics', $row->section_label);
        $this->assertSame('Room 204', $row->room_label);
        $this->assertSame('14:30:00', $row->start_time);
    }

    public function test_cannot_file_an_alp_you_do_not_advise(): void
    {
        $other = $this->makeAlp('Debate', $this->substitute);

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload(['alp_program_cycle_id' => $other->id]))
            ->assertSessionHasErrors('periods.0.alp_program_cycle_id');

        $this->assertDatabaseCount('work_substitution_plans', 0);
    }

    public function test_the_same_alp_session_cannot_be_covered_by_two_plans(): void
    {
        $this->submitted();

        $this->actingAs($this->teacher)
            ->post(route('work-substitution-plans.store'), $this->payload())
            ->assertSessionHasErrors('periods.0.alp_program_cycle_id');
    }

    public function test_substitute_with_their_own_alp_at_that_time_is_warned_not_blocked(): void
    {
        $this->makeAlp('Debate', $this->substitute);

        $plan = $this->save();

        $warnings = app(WorkSubstitutionPlanService::class)->warnings($plan);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('ALP – Debate', $warnings[0]);
        $this->assertStringContainsString('Payao, Loida', $warnings[0]);
    }

    public function test_coordinator_is_told_and_can_view_once_the_plan_is_approved(): void
    {
        $plan = $this->submitted();
        $this->actingAs($this->coordinator)->get(route('work-substitution-plans.show', $plan))->assertForbidden();

        app(WorkSubstitutionPlanService::class)->approve($plan, $this->head, null);

        $this->assertSame(1, $this->coordinator->notifications()->count());
        $this->actingAs($this->coordinator)->get(route('work-substitution-plans.show', $plan))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('plan.periods.0.is_alp', true)->where('plan.periods.0.tappable', false));
    }

    public function test_edit_form_gets_the_alp_link_back(): void
    {
        $plan = $this->save();

        $this->actingAs($this->teacher)->get(route('work-substitution-plans.edit', $plan))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('plan.periods.0.alp_program_cycle_id', $this->robotics->id));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function makeAlp(string $name, User $adviser): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $name, 'status' => 'active']);

        return AlpProgramCycle::create([
            'alp_program_id' => $program->id, 'school_year_id' => $this->sy->id,
            'adviser_id' => $adviser->id, 'coordinator_id' => $this->coordinator->id, 'status' => 'draft',
        ]);
    }

    private function candidates(string $date, string $from = '08:00', string $to = '17:00')
    {
        return $this->actingAs($this->teacher)
            ->getJson(route('work-substitution-plans.candidates', compact('date', 'from', 'to')))
            ->assertOk();
    }

    private function payload(array $period = []): array
    {
        return [
            'reason' => 'Official business',
            'periods' => [array_merge([
                'date' => self::WEDNESDAY,
                'alp_program_cycle_id' => $this->robotics->id,
                'start_time' => '15:10',
                'end_time' => '17:00',
                'substitute_user_id' => $this->substitute->id,
                'activities' => 'Continue the line follower build',
                'expected_output' => 'Working prototype',
            ], $period)],
        ];
    }

    private function save(array $period = []): WorkSubstitutionPlan
    {
        return app(WorkSubstitutionPlanService::class)->save($this->teacher, $this->payload($period));
    }

    private function submitted(): WorkSubstitutionPlan
    {
        return app(WorkSubstitutionPlanService::class)->submit($this->save(), $this->teacher, null);
    }
}
