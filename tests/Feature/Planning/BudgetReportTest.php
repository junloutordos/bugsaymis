<?php

namespace Tests\Feature\Planning;

use App\Models\CID\Competition;
use App\Models\CID\CompetitionParticipant;
use App\Models\Permission;
use App\Models\Planning\CalendarActivity;
use App\Models\Role;
use App\Models\User;
use App\Services\Planning\CalendarProposalService;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BudgetReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
    }

    private function budgetOfficer(): User
    {
        (new PlanningPermissionSeeder)->run();
        $u = $this->user();
        $u->roles()->attach(Role::where('name', 'Budget Officer')->firstOrFail()->id);

        return $u;
    }

    private function entry(string $title, float $budget, string $status = 'programmed', array $over = []): CalendarActivity
    {
        $a = CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => $title, 'status' => $status,
            'budget' => $budget, 'budget_remaining' => $status === 'cancelled' ? 0 : $budget, 'source' => 'planning',
        ], $over));
        $a->dates()->create(['date' => $over['_date'] ?? '2027-02-08']);

        return $a;
    }

    public function test_only_budget_holders_open_the_report_or_the_export(): void
    {
        $plain = $this->user();
        $this->actingAs($plain)->get(route('planning.calendar.budget-report'))->assertForbidden();
        $this->actingAs($plain)->get(route('planning.calendar.budget-report.export'))->assertForbidden();

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Planning/Calendar/BudgetReport'));
    }

    public function test_totals_reconcile_with_the_rows(): void
    {
        $this->entry('Programmed', 10000);
        $this->entry('Moved', 5000, 'rescheduled');
        $this->entry('Pending', 2000, 'proposed');
        $this->entry('Dropped', 3000, 'cancelled');

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report'))
            ->assertInertia(fn (Assert $p) => $p
                ->has('rows', 4)
                ->where('summary.on_calendar', 15000)
                ->where('summary.pending', 2000)
                ->where('summary.net', 17000)
                ->where('summary.cancelled', 3000)
                ->where('summary.entries', 3));
    }

    public function test_budget_released_by_a_logged_proposal_is_reported_as_reallocated(): void
    {
        $victim = $this->entry('Victim', 20000);
        $svc = app(CalendarProposalService::class);
        $p = $svc->start($this->user(), ['title' => 'Brand New Fair', 'budget' => 15000]);
        $svc->setCancellations($p, [$victim->id]);
        $svc->selectDates($p, ['2027-09-06']);
        $svc->apply($p, 5);

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report'))
            ->assertInertia(fn (Assert $page) => $page->where('summary.cancelled', 20000)->where('summary.reallocated', 20000)->where('summary.pending', 15000));
    }

    public function test_filters_narrow_rows_and_summary(): void
    {
        $this->entry('Act', 1000);
        $this->entry('Quiz Bee', 500, 'programmed', ['kind' => 'competition']);

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report', ['kind' => 'competition']))
            ->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.title', 'Quiz Bee')->where('summary.net', 500));
    }

    public function test_competition_rows_show_how_many_linked_records_and_awards_they_have(): void
    {
        $entry = $this->entry('Quiz Bee', 8000, 'programmed', ['kind' => 'competition']);
        $coach = $this->user();
        $c = Competition::create(['title' => 'Regional Quiz Bee', 'competition_type' => 'employee', 'level' => 'regional', 'date_from' => '2027-02-08', 'created_by' => $coach->id, 'calendar_activity_id' => $entry->id]);
        CompetitionParticipant::create(['competition_id' => $c->id, 'user_id' => $coach->id, 'role' => 'participant', 'award' => 'Gold']);
        CompetitionParticipant::create(['competition_id' => $c->id, 'user_id' => $this->user()->id, 'role' => 'participant', 'award' => null]);

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report'))
            ->assertInertia(fn (Assert $p) => $p->where('rows.0.competitions', 1)->where('rows.0.awards', 1));
    }

    public function test_the_csv_export_lists_the_filtered_rows_with_budgets(): void
    {
        $this->entry('Science Fair', 15000.5, 'programmed', ['kind' => 'activity']);

        $res = $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report.export'));

        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $body = $res->streamedContent();
        $this->assertStringContainsString('Title,Kind,Status', $body);
        $this->assertStringContainsString('Science Fair', $body);
        $this->assertStringContainsString('15000.50', $body);
    }

    public function test_the_csv_export_neutralises_spreadsheet_formulas_in_titles(): void
    {
        $this->entry('=HYPERLINK("http://evil.example","click")', 100);
        $this->entry('+1+1', 100);

        $body = $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report.export'))->streamedContent();

        $this->assertStringNotContainsString("\n=HYPERLINK", $body);
        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringContainsString("'+1+1", $body);
    }

    public function test_a_competition_can_be_linked_to_its_calendar_entry_and_budget_shows_only_to_budget_holders(): void
    {
        (new PlanningPermissionSeeder)->run();
        $entry = $this->entry('Quiz Bee', 8000, 'programmed', ['kind' => 'competition']);
        $role = Role::firstOrCreate(['name' => 'Staff']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'cid.competitions.view'], ['module' => 'CID'])->id]);
        $coach = $this->user();
        $coach->roles()->attach($role->id);

        $this->actingAs($coach)->post(route('cid.competitions.store'), [
            'title' => 'Regional Quiz Bee', 'competition_type' => 'employee', 'level' => 'regional', 'date_from' => '2027-02-08',
            'employees' => [['user_id' => $coach->id, 'award' => 'Gold']], 'calendar_activity_id' => $entry->id,
        ])->assertRedirect();

        $this->assertSame($entry->id, (int) Competition::firstOrFail()->calendar_activity_id);

        $this->actingAs($coach)->get(route('cid.competitions.index'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('competitions.0.calendar.title', 'Quiz Bee')
                ->missing('competitions.0.calendar.budget')
                ->where('calendarEntries.0.title', 'Quiz Bee')
                ->missing('calendarEntries.0.budget'));

        $officer = $this->budgetOfficer();
        $officer->roles()->attach($role->id);
        $this->actingAs($officer)->get(route('cid.competitions.index'))
            ->assertInertia(fn (Assert $p) => $p->where('competitions.0.calendar.budget', 8000));
    }

    private function coach(): User
    {
        (new PlanningPermissionSeeder)->run();
        $role = Role::firstOrCreate(['name' => 'Staff']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'cid.competitions.view'], ['module' => 'CID'])->id]);
        $u = $this->user();
        $u->roles()->attach($role->id);

        return $u;
    }

    private function competitionPayload(User $coach, array $over = []): array
    {
        return array_merge([
            'title' => 'Regional Quiz Bee', 'competition_type' => 'employee', 'level' => 'regional', 'date_from' => '2027-02-08',
            'employees' => [['user_id' => $coach->id, 'award' => '']],
        ], $over);
    }

    public function test_competitions_can_only_link_to_open_competition_entries(): void
    {
        $coach = $this->coach();
        $activityKind = $this->entry('Science Fair', 1000);
        $cancelled = $this->entry('Old Bee', 1000, 'cancelled', ['kind' => 'competition']);

        foreach ([$activityKind, $cancelled] as $bad) {
            $this->actingAs($coach)->postJson(route('cid.competitions.store'), $this->competitionPayload($coach, ['calendar_activity_id' => $bad->id]))
                ->assertUnprocessable()->assertJsonValidationErrors('calendar_activity_id');
        }
        $this->assertSame(0, Competition::count());
    }

    public function test_an_existing_link_stays_valid_on_edit_even_after_the_entry_is_cancelled(): void
    {
        $coach = $this->coach();
        $entry = $this->entry('Quiz Bee', 1000, 'programmed', ['kind' => 'competition']);
        $this->actingAs($coach)->post(route('cid.competitions.store'), $this->competitionPayload($coach, ['calendar_activity_id' => $entry->id]));
        $c = Competition::firstOrFail();
        $entry->update(['status' => 'cancelled']);

        $this->actingAs($coach)->putJson(route('cid.competitions.update', $c), $this->competitionPayload($coach, ['title' => 'Renamed', 'calendar_activity_id' => $entry->id]))->assertRedirect();

        $this->assertSame('Renamed', $c->fresh()->title);
        $this->assertSame($entry->id, (int) $c->fresh()->calendar_activity_id);
    }

    public function test_only_competition_entries_report_linked_records(): void
    {
        $activity = $this->entry('Science Fair', 1000);
        $coach = $this->user();
        Competition::create(['title' => 'Stray', 'competition_type' => 'employee', 'level' => 'campus', 'date_from' => '2027-02-08', 'created_by' => $coach->id, 'calendar_activity_id' => $activity->id]);

        $this->actingAs($this->budgetOfficer())->get(route('planning.calendar.budget-report'))
            ->assertInertia(fn (Assert $p) => $p->where('rows.0.competitions', 0));
    }
}
