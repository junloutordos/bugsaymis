<?php

namespace Tests\Feature\Planning;

use App\Mail\CalendarNoticeMail;
use App\Models\Planning\CalendarActivity;
use App\Models\Planning\CalendarDateChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use App\Services\Planning\CalendarProposalService;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
    }

    private function act(array $dates, array $over = []): CalendarActivity
    {
        $budget = $over['budget'] ?? 10000;
        $a = CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => 'Act '.uniqid(), 'status' => 'programmed',
            'budget' => $budget, 'budget_remaining' => $budget, 'source' => 'planning',
        ], $over));
        foreach ($dates as $d) {
            $a->dates()->create(['date' => $d]);
        }

        return $a;
    }

    private function planner(): User
    {
        (new PlanningPermissionSeeder)->run();
        $u = $this->user();
        $u->roles()->attach(Role::where('name', 'Planning Officer')->firstOrFail()->id);

        return $u;
    }

    private function svc(): CalendarProposalService
    {
        return app(CalendarProposalService::class);
    }

    /** A proposal by $me that conflicts with an entry held by $holder. Returns [proposal, request]. */
    private function conflict(User $me, ?User $holder): array
    {
        $this->act(['2027-03-10'], ['proponent_id' => $holder?->id, 'title' => 'Held']);
        $mine = $this->act(['2027-03-24'], ['proponent_id' => $me->id, 'title' => 'Mine']);
        $p = $this->svc()->start($me, ['activity_id' => $mine->id, 'title' => 'Mine', 'budget' => 10000]);
        $this->svc()->selectDates($p, ['2027-03-10']);

        return [$p, CalendarDateChangeRequest::firstOrFail()];
    }

    public function test_the_date_holder_is_notified_in_app_and_by_email_when_asked(): void
    {
        Notification::fake();
        Mail::fake();
        $holder = $this->user();
        $me = $this->user();

        $this->conflict($me, $holder);

        Notification::assertSentTo($holder, RequestStatusNotification::class);
        Mail::assertQueued(CalendarNoticeMail::class, fn ($m) => $m->hasTo($holder->email));
    }

    public function test_a_holderless_conflict_goes_to_the_planning_officers(): void
    {
        Notification::fake();
        Mail::fake();
        $planner = $this->planner();

        $this->conflict($this->user(), null);

        Notification::assertSentTo($planner, RequestStatusNotification::class);
    }

    public function test_the_proponent_hears_the_holders_answer(): void
    {
        Notification::fake();
        Mail::fake();
        $me = $this->user();
        [, $req] = $this->conflict($me, $this->user());

        $this->svc()->respond($req, false);

        Notification::assertSentTo($me, RequestStatusNotification::class, fn ($n) => str_contains($n->newStatus, 'kept'));
    }

    public function test_entries_cancelled_or_moved_by_a_logged_proposal_notify_their_owners(): void
    {
        Notification::fake();
        Mail::fake();
        $victimOwner = $this->user();
        $victim = $this->act(['2027-05-03'], ['budget' => 20000, 'proponent_id' => $victimOwner->id]);
        $me = $this->user();
        $p = $this->svc()->start($me, ['title' => 'Brand New Fair', 'budget' => 15000]);
        $this->svc()->setCancellations($p, [$victim->id]);
        $this->svc()->selectDates($p, ['2027-05-10']);

        $this->svc()->apply($p, 77);

        Notification::assertSentTo($victimOwner, RequestStatusNotification::class, fn ($n) => str_contains($n->newStatus, 'cancelled'));
    }

    public function test_the_escalation_command_flags_only_overdue_pending_requests_and_is_idempotent(): void
    {
        Notification::fake();
        Mail::fake();
        $planner = $this->planner();
        $holder = $this->user();
        [, $req] = $this->conflict($this->user(), $holder);

        $this->artisan('calendar:escalate-change-requests')->assertSuccessful();
        $this->assertSame('pending', $req->fresh()->status); // not due yet

        $req->update(['due_at' => now()->subHour()]);
        $this->artisan('calendar:escalate-change-requests')->assertSuccessful();
        $this->assertSame('escalated', $req->fresh()->status);
        Notification::assertSentTo($planner, RequestStatusNotification::class, fn ($n) => str_contains($n->newStatus, 'escalated'));

        $before = Notification::sent($planner, RequestStatusNotification::class)->count();
        $this->artisan('calendar:escalate-change-requests')->assertSuccessful();
        $this->assertSame($before, Notification::sent($planner, RequestStatusNotification::class)->count());
    }

    public function test_escalated_requests_count_on_the_planning_officers_banner(): void
    {
        $planner = $this->planner();
        [, $req] = $this->conflict($this->user(), $this->user());
        $req->update(['status' => 'escalated']);

        $this->actingAs($planner)->get(route('planning.calendar.index'))->assertInertia(fn (Assert $p) => $p->where('pendingRequests', 1));
    }

    public function test_the_notice_email_renders_with_its_rows_and_button(): void
    {
        $html = (new CalendarNoticeMail('Maria', 'Date change requested', 'Someone needs your dates.', ['Dates wanted' => 'Mar 10, 2027'], 'https://mis.example/planning/calendar', 'Review the request', 'Answer within 3 working days.', 'Please answer'))->render();

        $this->assertStringContainsString('Hello <strong>Maria</strong>', $html);
        $this->assertStringContainsString('Mar 10, 2027', $html);
        $this->assertStringContainsString('Review the request', $html);
        $this->assertStringContainsString('Answer within 3 working days.', $html);
    }
}
