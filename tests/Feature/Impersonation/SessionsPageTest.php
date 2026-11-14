<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\ImpersonationSession;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The View as page (Tools → View as): start panel, session records, drawer, export. */
class SessionsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Ada Admin']);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->otherAdmin = User::factory()->create(['name' => 'Ben Admin']);
        $this->otherAdmin->roles()->attach(Role::where('name', 'Administrator')->first()->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeSession(array $o = []): ImpersonationSession
    {
        return ImpersonationSession::create(array_merge([
            'admin_id' => $this->admin->id, 'kind' => 'employee', 'target_id' => 1, 'target_name' => 'Maria Santos',
            'target_roles' => ['Staff'], 'reason' => 'ERR-0199 repro', 'started_at' => now()->subMinutes(30),
            'expires_at' => now()->addMinutes(30), 'ended_at' => now()->subMinutes(16), 'end_reason' => 'exited',
            'actions_count' => 3, 'rehearsals_count' => 1, 'blocked_count' => 1, 'mail_held_count' => 2,
        ], $o));
    }

    public function test_only_administrators_can_open_the_page(): void
    {
        $staff = User::factory()->create();
        $staff->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($staff)->get(route('impersonate.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('impersonate.index'))->assertOk();
    }

    public function test_the_page_lists_every_administrators_sessions_with_plain_labels(): void
    {
        $this->makeSession();
        $this->makeSession(['admin_id' => $this->otherAdmin->id, 'target_name' => 'Juan Cruz', 'end_reason' => 'expired']);

        $this->actingAs($this->admin)->get(route('impersonate.index'))
            ->assertInertia(fn (Assert $p) => $p
                ->component('Impersonation/Index')
                ->has('sessions', 2)
                ->where('sessions.0.admin', fn ($v) => in_array($v, ['Ada Admin', 'Ben Admin'], true))
                ->has('stats')
                ->has('options.admins', 2)
                ->where('pagination.total', 2));
    }

    public function test_a_session_row_reads_plainly(): void
    {
        $this->makeSession();

        $row = $this->actingAs($this->admin)->get(route('impersonate.index'))->inertiaProps('sessions.0');

        $this->assertSame('Maria Santos', $row['target']);
        $this->assertSame('employee', $row['kind']);
        $this->assertSame('Ada Admin', $row['admin']);
        $this->assertSame('Exited', $row['outcome']);
        $this->assertSame('14 min', $row['length']);
        $this->assertSame([3, 1, 1, 2], [$row['actions'], $row['rehearsals'], $row['blocked'], $row['mail_held']]);
        $this->assertFalse($row['live']);
    }

    public function test_live_and_timed_out_sessions_are_labelled(): void
    {
        $this->makeSession(['ended_at' => null, 'end_reason' => null, 'target_name' => 'Live One']);
        $this->makeSession(['ended_at' => null, 'end_reason' => null, 'started_at' => now()->subHours(3), 'expires_at' => now()->subHours(2), 'target_name' => 'Gone One']);

        $rows = collect($this->actingAs($this->admin)->get(route('impersonate.index'))->inertiaProps('sessions'))->keyBy('target');

        $this->assertTrue($rows['Live One']['live']);
        $this->assertSame('Live', $rows['Live One']['outcome']);
        $this->assertSame('Timed out', $rows['Gone One']['outcome']);
        $this->assertSame('60 min', $rows['Gone One']['length']);
    }

    public function test_filters(): void
    {
        $this->actingAs($this->admin);
        $this->makeSession(['target_name' => 'Maria Santos', 'reason' => 'leave screen']);
        $this->makeSession(['kind' => 'student', 'target_name' => 'DELA CRUZ, JUAN', 'target_roles' => ['Student'], 'reason' => 'portal bug', 'admin_id' => $this->otherAdmin->id, 'end_reason' => 'signed_out']);
        $this->makeSession(['target_name' => 'Old One', 'started_at' => now()->subDays(40), 'expires_at' => now()->subDays(40)->addHour(), 'ended_at' => now()->subDays(40)->addMinutes(5)]);
        $this->makeSession(['ended_at' => null, 'end_reason' => null, 'target_name' => 'Live One']);
        $this->makeSession(['ended_at' => null, 'end_reason' => null, 'started_at' => now()->subHours(3), 'expires_at' => now()->subHours(2), 'target_name' => 'Gone One']);

        $names = fn (array $q) => collect($this->get(route('impersonate.index', $q))->inertiaProps('sessions'))->pluck('target')->sort()->values()->all();

        $this->assertSame(['DELA CRUZ, JUAN'], $names(['kind' => 'student']));
        $this->assertSame(['Maria Santos'], $names(['q' => 'leave']));
        $this->assertSame(['DELA CRUZ, JUAN'], $names(['q' => 'portal bug']));
        $this->assertSame(['DELA CRUZ, JUAN'], $names(['admin_id' => $this->otherAdmin->id]));
        $this->assertSame(['DELA CRUZ, JUAN'], $names(['end_reason' => 'signed_out']));
        $this->assertSame(['Live One'], $names(['end_reason' => 'live']));
        $this->assertSame(['Gone One'], $names(['end_reason' => 'timed_out']));
        $this->assertSame(['Old One'], $names(['to' => now()->subDays(30)->toDateString()]));
        $this->assertNotContains('Old One', $names(['from' => now()->subDays(30)->toDateString()]));
    }

    public function test_this_months_numbers(): void
    {
        $this->makeSession();                                                               // 3/1/1/2
        $this->makeSession(['target_id' => 2, 'target_name' => 'Other', 'actions_count' => 0, 'rehearsals_count' => 4, 'blocked_count' => 0, 'mail_held_count' => 0]);
        $this->makeSession(['target_id' => 1, 'started_at' => now()->subMonths(2), 'expires_at' => now()->subMonths(2)->addHour(), 'ended_at' => now()->subMonths(2)->addMinute()]); // last quarter: not counted

        $stats = $this->actingAs($this->admin)->get(route('impersonate.index'))->inertiaProps('stats');

        $this->assertSame([2, 2, 5, 1], [$stats['sessions'], $stats['people'], $stats['rehearsals'], $stats['blocked']]);
    }

    public function test_pagination_follows_per_page(): void
    {
        foreach (range(1, 30) as $i) {
            $this->makeSession(['target_id' => $i, 'target_name' => "Person {$i}"]);
        }

        $page = $this->actingAs($this->admin)->get(route('impersonate.index', ['per_page' => 25]));

        $this->assertCount(25, $page->inertiaProps('sessions'));
        $this->assertSame(30, $page->inertiaProps('pagination.total'));
    }

    public function test_the_drawer_shows_exactly_that_sessions_activity(): void
    {
        $a = $this->makeSession();
        $b = $this->makeSession(['target_name' => 'Other Person']);
        foreach ([[$a, 'impersonation.started'], [$a, 'edit'], [$a, 'impersonation.rehearsal'], [$a, 'impersonation.ended'], [$b, 'edit']] as [$s, $action]) {
            AuditLog::create(['user_id' => 1, 'impersonator_id' => $this->admin->id, 'impersonation_session_id' => $s->id, 'action' => $action]);
        }

        $json = $this->actingAs($this->admin)->getJson(route('impersonate.sessions.show', $a))->assertOk()->json();

        $this->assertSame('Maria Santos', $json['session']['target']);
        $this->assertCount(4, $json['events']);
        $this->assertSame('Tried a signing action in rehearsal (nothing was saved)', $json['events'][2]['what']);
        $this->assertSame('orange', $json['events'][2]['color']);
    }

    public function test_the_drawer_for_a_student_session_reads_student_rows(): void
    {
        $s = $this->makeSession(['kind' => 'student', 'target_name' => 'DELA CRUZ, JUAN']);
        \App\Models\StudentAuditLog::create(['actor_type' => 'student', 'actor_name' => 'DELA CRUZ, JUAN', 'channel' => 'portal', 'category' => 'write',
            'action' => 'student.portal.profile.save', 'impersonator_id' => $this->admin->id, 'impersonation_session_id' => $s->id]);

        $events = $this->actingAs($this->admin)->getJson(route('impersonate.sessions.show', $s))->assertOk()->json('events');

        $this->assertCount(1, $events);
        $this->assertSame('Saved a section of their profile', $events[0]['what']);
    }

    public function test_only_administrators_can_open_a_drawer(): void
    {
        $s = $this->makeSession();
        $staff = User::factory()->create();
        $staff->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($staff)->getJson(route('impersonate.sessions.show', $s))->assertForbidden();
    }

    public function test_csv_export_respects_filters(): void
    {
        $this->makeSession();
        $this->makeSession(['kind' => 'student', 'target_name' => 'DELA CRUZ, JUAN', 'target_roles' => ['Student']]);

        $csv = $this->actingAs($this->admin)->get(route('impersonate.export', ['kind' => 'student']))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();

        $this->assertStringContainsString('Viewed as', $csv);
        $this->assertStringContainsString('DELA CRUZ, JUAN', $csv);
        $this->assertStringNotContainsString('Maria Santos', $csv);
    }

    public function test_exit_lands_on_the_view_as_page(): void
    {
        $target = User::factory()->create();
        $target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);

        $this->actingAs($this->admin)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])->assertOk();

        $this->postJson(route('impersonate.leave'))->assertOk()->assertJsonPath('redirect', route('impersonate.index'));
    }
}
