<?php

namespace Tests\Feature\Seaap;

use App\Mail\SeaapReminderMail;
use App\Models\Seaap\Task;
use App\Services\Seaap\ProgressService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesSeaapFixtures;
use Tests\TestCase;

/** The coordinator's view of an open adviser evaluation: the dashboard card, the sidebar badge and the reminder. */
class ProgressTest extends TestCase
{
    use CreatesSeaapFixtures, RefreshDatabase;

    private $coordinator;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->coordinator = $this->staff(['alp.view', 'alp.coordinate']);
    }

    /** Robotics: 1 of 3 answered. Chess: 2 of 2 answered. */
    private function evaluation(): array
    {
        $robotics = $this->club('Robotics');
        $chess = $this->club('Chess');
        $mine = [$this->member($robotics, 'Reyes'), $this->member($robotics, 'Santos'), $this->member($robotics, 'Cruz')];
        $theirs = [$this->member($chess, 'Lim'), $this->member($chess, 'Tan')];
        $period = $this->opened();
        Task::where('student_id', $mine[0]->student_id)->update(['status' => 'submitted']);
        Task::whereIn('student_id', [$theirs[0]->student_id, $theirs[1]->student_id])->update(['status' => 'submitted']);

        return [$period, $robotics, $chess, $mine];
    }

    public function test_progress_counts_answers_per_club_with_the_slowest_first(): void
    {
        [$period, $robotics] = $this->evaluation();

        $progress = app(ProgressService::class)->open();

        $this->assertSame($period->id, $progress['id']);
        $this->assertSame(5, $progress['eligible']);
        $this->assertSame(3, $progress['answered']);
        $this->assertSame(2, $progress['pending']);
        $this->assertSame(60, $progress['rate']);
        $this->assertSame(['Robotics', 'Chess'], array_column($progress['clubs'], 'club'));
        $this->assertSame(33, $progress['clubs'][0]['rate']);
        $this->assertSame($robotics->id, $progress['clubs'][0]['cycle_id']);
        $this->assertSame(2, app(ProgressService::class)->pendingCount());
    }

    public function test_nothing_is_reported_when_no_evaluation_is_open(): void
    {
        $this->assertNull(app(ProgressService::class)->open());
        $this->assertSame(0, app(ProgressService::class)->pendingCount());
    }

    public function test_the_dashboard_carries_the_progress_only_for_those_who_see_every_club(): void
    {
        $this->evaluation();

        $mine = $this->actingAs($this->coordinator)->get(route('alp.index'))->assertOk()->viewData('page')['props'];
        $this->assertSame(60, $mine['seaap']['rate']);
        $this->assertTrue($mine['canRemindSeaap']);
        $this->assertSame(2, $mine['alpSeaapPendingCount']);

        $adviser = $this->staff(['alp.view', 'alp.advise']);
        $theirs = $this->actingAs($adviser)->get(route('alp.index'))->assertOk()->viewData('page')['props'];
        $this->assertNull($theirs['seaap']);
        $this->assertFalse($theirs['canRemindSeaap']);
        $this->assertSame(0, $theirs['alpSeaapPendingCount']);
    }

    public function test_a_reminder_goes_only_to_members_who_have_not_answered(): void
    {
        Mail::fake();
        $push = $this->mock(StudentPushService::class);
        [$period, , , $mine] = $this->evaluation();
        DB::table('students')->whereIn('id', collect($mine)->pluck('student_id'))->update(['student_email' => 'x@example.test']);
        DB::table('students')->where('id', $mine[1]->student_id)->update(['student_email' => 'santos@example.test']);
        $push->shouldReceive('send')->twice();

        $this->actingAs($this->coordinator)->postJson(route('alp.seaap.remind', $period->id))->assertOk()->assertJson(['sent' => 2]);

        Mail::assertSent(SeaapReminderMail::class, 2);
        Mail::assertSent(SeaapReminderMail::class, fn ($m) => $m->hasTo('santos@example.test'));
    }

    public function test_a_reminder_can_be_limited_to_one_club_and_is_not_repeated_within_hours(): void
    {
        Mail::fake();
        $this->mock(StudentPushService::class)->shouldReceive('send')->andReturnTrue();
        [$period, $robotics, $chess] = $this->evaluation();

        $this->actingAs($this->coordinator)->postJson(route('alp.seaap.remind', $period->id), ['cycle_id' => $chess->id])
            ->assertOk()->assertJson(['sent' => 0]);
        $this->actingAs($this->coordinator)->postJson(route('alp.seaap.remind', $period->id), ['cycle_id' => $robotics->id])
            ->assertOk()->assertJson(['sent' => 2]);
        $this->actingAs($this->coordinator)->postJson(route('alp.seaap.remind', $period->id), ['cycle_id' => $robotics->id])
            ->assertStatus(429);
    }

    public function test_only_managers_can_remind_and_only_while_the_evaluation_is_open(): void
    {
        $this->mock(StudentPushService::class)->shouldReceive('send')->never();
        [$period] = $this->evaluation();

        $this->actingAs($this->staff(['alp.view', 'alp.advise']))->postJson(route('alp.seaap.remind', $period->id))->assertForbidden();

        app(\App\Services\Seaap\PeriodService::class)->close($period, $this->coordinator);
        $this->actingAs($this->coordinator)->postJson(route('alp.seaap.remind', $period->id))->assertStatus(422);
    }

    public function test_the_reports_hub_lists_every_register_and_consolidated_report(): void
    {
        $props = $this->actingAs($this->staff(['alp.view']))->get(route('alp.reports.hub'))->assertOk()->viewData('page')['props'];

        $this->assertCount(6, $props['registers']);
        $this->assertCount(9, $props['consolidated']);
        foreach ($props['registers'] as $register) {
            $this->actingAs($this->coordinator)->get(route('alp.reports.index', $register['type']))->assertOk();
        }
        foreach ($props['consolidated'] as $report) {
            $this->actingAs($this->coordinator)->get(route('alp.reports.consolidated.show', $report['key']))->assertOk();
        }
    }

    public function test_every_route_the_alp_sidebar_group_links_to_exists(): void
    {
        $nav = file_get_contents(base_path('resources/js/Layouts/navigation.js'));
        $start = strpos($nav, 'label: "Alternative Learning Program"');
        $this->assertNotFalse($start);
        $block = substr($nav, $start, strpos($nav, 'label: "Laboratory Management"', $start) - $start);

        preg_match_all('/href: route\("([^"]+)"\)/', $block, $hrefs);
        $this->assertGreaterThanOrEqual(7, count($hrefs[1]));
        foreach ($hrefs[1] as $name) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name), "Sidebar links to a missing route: {$name}");
        }
        // The active-state patterns must also name real routes (a trailing .* is a prefix).
        preg_match_all('/routeName: "([^"]+)"/', $block, $patterns);
        foreach (explode('|', implode('|', $patterns[1])) as $pattern) {
            $prefix = rtrim($pattern, '*');
            $found = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutesByName())->keys()
                ->contains(fn ($name) => str_ends_with($pattern, '*') ? str_starts_with($name, $prefix) : $name === $pattern);
            $this->assertTrue($found, "Sidebar highlights a route that does not exist: {$pattern}");
        }
    }
}
