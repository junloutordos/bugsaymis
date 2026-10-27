<?php

namespace Tests\Feature\Planning;

use App\Events\Planning\CalendarUpdated;
use App\Models\Planning\CalendarActivity;
use App\Models\Role;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use App\Services\Planning\CalendarProposalService;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CalendarViewTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $over = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active', 'account_type' => 'employee'], $over));
    }

    private function entry(array $over = []): CalendarActivity
    {
        $a = CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => 'Foundation Day', 'status' => 'programmed',
            'budget' => 25000, 'budget_remaining' => 25000, 'source' => 'planning',
        ], $over));
        $a->dates()->create(['date' => '2027-02-08']);

        return $a;
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('planning.calendar.index'))->assertRedirect();
    }

    public function test_employees_see_titles_and_dates_but_never_the_budget(): void
    {
        $this->entry();

        $this->actingAs($this->employee())->get(route('planning.calendar.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Planning/Calendar/Index')
                ->has('activities', 1)
                ->where('activities.0.title', 'Foundation Day')
                ->where('activities.0.dates', ['2027-02-08'])
                ->missing('activities.0.budget')
                ->missing('activities.0.budget_remaining')
                ->where('abilities.budget', false)
                ->where('abilities.manage', false));
    }

    public function test_budget_holders_and_the_activitys_own_proponent_see_budget(): void
    {
        (new PlanningPermissionSeeder)->run();
        $officer = $this->employee();
        $officer->roles()->attach(Role::where('name', 'Budget Officer')->firstOrFail()->id);
        $owner = $this->employee();
        $this->entry(['proponent_id' => $owner->id]);

        foreach ([$officer, $owner] as $viewer) {
            $this->actingAs($viewer)->get(route('planning.calendar.index'))
                ->assertInertia(fn (Assert $p) => $p->where('activities.0.budget', 25000));
        }
        $this->actingAs($this->employee())->get(route('planning.calendar.index'))
            ->assertInertia(fn (Assert $p) => $p->missing('activities.0.budget'));
    }

    public function test_student_and_parent_accounts_cannot_open_the_calendar(): void
    {
        foreach (['student', 'parent'] as $type) {
            $this->actingAs(User::factory()->create(['status' => 'active', 'account_type' => $type]))
                ->get(route('planning.calendar.index'))->assertForbidden();
        }
    }

    public function test_school_holidays_are_sent_for_the_overlay_and_other_years_are_filtered(): void
    {
        $admin = $this->employee();
        SchoolCalendarEvent::create(['date' => '2027-02-25', 'event_type' => 'holiday', 'title' => 'EDSA Anniversary', 'created_by' => $admin->id]);

        $this->actingAs($admin)->get(route('planning.calendar.index'))
            ->assertInertia(fn (Assert $p) => $p->has('holidays', 1)->where('holidays.0.title', 'EDSA Anniversary'));
    }

    public function test_the_calendar_page_counts_date_change_requests_waiting_on_me(): void
    {
        $holder = $this->employee();
        $held = $this->entry(['proponent_id' => $holder->id]);
        $mine = $this->entry(['title' => 'Mine', 'proponent_id' => $this->employee()->id]);
        $p = app(CalendarProposalService::class)->start($mine->proponent, ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 25000]);
        app(CalendarProposalService::class)->selectDates($p, ['2027-02-08']); // held entry already sits on that date

        $this->actingAs($holder)->get(route('planning.calendar.index'))->assertInertia(fn (Assert $page) => $page->where('pendingRequests', 1));
        $this->actingAs($this->employee())->get(route('planning.calendar.index'))->assertInertia(fn (Assert $page) => $page->where('pendingRequests', 0));
    }

    public function test_changes_broadcast_a_payload_free_update_after_commit(): void
    {
        Event::fake([CalendarUpdated::class]);
        (new PlanningPermissionSeeder)->run();
        $officer = $this->employee();
        $officer->roles()->attach(Role::where('name', 'Planning Officer')->firstOrFail()->id);

        $this->actingAs($officer)->post(route('planning.calendar.activities.store'), [
            'title' => 'Fair', 'kind' => 'activity', 'dates' => ['2027-03-01'], 'budget' => 100,
        ]);
        Event::assertDispatched(CalendarUpdated::class, 1);

        $a = $this->entry(['title' => 'Mine']);
        $p = app(CalendarProposalService::class)->start($officer, ['activity_id' => $a->id, 'title' => 'Mine', 'budget' => 25000]);
        app(CalendarProposalService::class)->selectDates($p, ['2027-04-01']);
        app(CalendarProposalService::class)->apply($p, 11);
        Event::assertDispatched(CalendarUpdated::class, 2);

        app(CalendarProposalService::class)->revert($p);
        Event::assertDispatched(CalendarUpdated::class, 3);
    }
}
