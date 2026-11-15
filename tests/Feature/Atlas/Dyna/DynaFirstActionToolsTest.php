<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaUserSetting;
use App\Models\Calendar\CalendarEvent;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\CreateReminderTool;
use App\Services\Atlas\Dyna\Tools\NavigateToPageTool;
use App\Services\Atlas\Dyna\Tools\PrepareLeaveApplicationTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Atlas\Dyna\Concerns\AssertsJsonSafeToolResult;
use Tests\TestCase;

class DynaFirstActionToolsTest extends TestCase
{
    use AssertsJsonSafeToolResult;
    use RefreshDatabase;

    private function userWith(array $roles = [], array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach ($permissions as $p) {
                $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p]);
                $role->permissions()->syncWithoutDetaching([$perm->id]);
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    public function test_navigate_returns_a_link_for_a_page_the_user_may_open(): void
    {
        $admin = $this->userWith(['Administrator']);

        $out = app(NavigateToPageTool::class)->execute($admin, ['route' => 'dyna-access.index']);

        $this->assertSame(route('dyna-access.index'), $out['navigate']['url']);
        $this->assertSame('Dyna access', $out['navigate']['label']);
    }

    public function test_navigate_refuses_a_page_the_users_role_cannot_open(): void
    {
        $staff = $this->userWith(['Staff']);

        $out = app(NavigateToPageTool::class)->execute($staff, ['route' => 'dyna-access.index']);

        $this->assertSame(['error' => "That page isn't available for your role."], $out);
    }

    public function test_navigate_refuses_unknown_non_get_and_parameterised_routes(): void
    {
        $admin = $this->userWith(['Administrator']);
        $tool = app(NavigateToPageTool::class);

        $this->assertArrayHasKey('error', $tool->execute($admin, ['route' => 'no.such.route']));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['route' => 'dyna-access.global.update'])); // PATCH
        $this->assertArrayHasKey('error', $tool->execute($admin, ['route' => 'dyna.web.conversations.show'])); // needs a parameter
    }

    public function test_reminder_is_proposed_then_creates_a_calendar_event_with_a_reminder_on_confirm(): void
    {
        $user = $this->userWith(['Staff']);
        $when = now()->addDays(2)->setTime(14, 0)->toIso8601String();

        $out = app(CreateReminderTool::class)->execute($user, ['title' => 'Submit DTR', 'starts_at' => $when, 'minutes_before' => 30]);

        $this->assertTrue($out['needs_confirmation']);
        $this->assertSame(0, CalendarEvent::count());

        app(DynaActionService::class)->confirm($user, $out['pending_action_id'], 'tap');

        $event = CalendarEvent::where('user_id', $user->id)->first();
        $this->assertSame('Submit DTR', $event->title);
        $this->assertSame(30, $event->reminders->first()->minutes_before);
        $this->assertNoNonScalarLeaves(app(DynaActionService::class)->confirm($user, $out['pending_action_id'], 'tap'));
    }

    public function test_reminder_commits_immediately_in_auto_mode(): void
    {
        $user = $this->userWith(['Staff']);
        DynaUserSetting::create(['user_id' => $user->id, 'confirm_mode' => 'auto']);

        $out = app(CreateReminderTool::class)->execute($user->fresh(), ['title' => 'Call HR', 'starts_at' => now()->addDay()->toIso8601String()]);

        $this->assertTrue($out['committed']);
        $this->assertSame(1, CalendarEvent::count());
    }

    public function test_reminder_in_the_past_is_refused_before_asking_for_confirmation(): void
    {
        $user = $this->userWith(['Staff']);

        $out = app(CreateReminderTool::class)->execute($user, ['title' => 'Too late', 'starts_at' => now()->subHour()->toIso8601String()]);

        $this->assertSame(['error' => "That time has already passed. Pick a time in the future."], $out);
    }

    public function test_reminder_is_refused_while_an_administrator_is_viewing_as_someone(): void
    {
        $user = $this->userWith(['Staff']);
        $this->mock(\App\Services\Impersonation\ImpersonationService::class, fn ($m) => $m->shouldReceive('isActive')->andReturn(true));

        $out = app(CreateReminderTool::class)->execute($user, ['title' => 'x', 'starts_at' => now()->addDay()->toIso8601String()]);

        $this->assertSame(['error' => 'Read-only while viewing as another user.'], $out);
    }

    public function test_prepare_leave_returns_a_prefilled_link_and_never_files(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file', 'hr.leave.view']);
        LeaveType::factory()->create(['code' => 'VL', 'name' => 'Vacation Leave', 'is_active' => true]);

        $out = app(PrepareLeaveApplicationTool::class)->execute($user, [
            'leave_type' => 'VL', 'dates' => ['2026-12-01', '2026-12-02', '2026-12-05'], 'reason' => 'Family trip',
        ]);

        $this->assertNoNonScalarLeaves($out);
        $this->assertSame(2.0, (float) $out['working_days']); // Dec 5 2026 is a Saturday
        $this->assertStringContainsString(route('hr.leave.create'), $out['navigate']['url']);
        $this->assertStringContainsString('dyna_type=VL', $out['navigate']['url']);
        $this->assertStringContainsString('dyna_dates=2026-12-01%2C2026-12-02%2C2026-12-05', $out['navigate']['url']);
        $this->assertSame(0, \App\Models\HR\LeaveApplication::count());
    }

    public function test_prepare_leave_rejects_an_unknown_leave_type_and_missing_dates(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file']);
        $tool = app(PrepareLeaveApplicationTool::class);

        $this->assertArrayHasKey('error', $tool->execute($user, ['leave_type' => 'ZZ', 'dates' => ['2026-12-01']]));
        $this->assertArrayHasKey('error', $tool->execute($user, ['leave_type' => 'VL', 'dates' => []]));
        $this->assertArrayHasKey('error', $tool->execute($user, ['leave_type' => 'VL', 'dates' => ['not-a-date']]));
    }

    public function test_tool_access_config_covers_the_new_tools(): void
    {
        $staff = $this->userWith(['Staff']);
        $registry = app(DynaToolRegistry::class);

        $this->assertTrue($registry->allows($staff, 'navigate_to_page'));
        $this->assertTrue($registry->allows($staff, 'create_reminder'));
        $this->assertFalse($registry->allows($staff, 'prepare_leave_application')); // needs hr.leave.file
    }

    public function test_the_stream_forwards_a_navigate_result_to_the_client(): void
    {
        $admin = $this->userWith(['Administrator']);
        $conversation = \App\Models\Atlas\DynaConversation::create(['user_id' => $admin->id]);

        $toolTurn = [
            ['contentBlockStart' => ['contentBlockIndex' => 0, 'start' => ['toolUse' => ['toolUseId' => 't1', 'name' => 'navigate_to_page']]]],
            ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['toolUse' => ['input' => '{"route":"dyna-access.index"}']]]],
            ['messageStop' => ['stopReason' => 'tool_use']],
        ];
        $final = [['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['text' => 'Opening it.']]], ['messageStop' => ['stopReason' => 'end_turn']]];

        $bedrock = \Mockery::mock(\Aws\BedrockRuntime\BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->twice()->andReturn(
            new \Aws\Result(['stream' => new \ArrayIterator($toolTurn)]),
            new \Aws\Result(['stream' => new \ArrayIterator($final)]),
        );
        $factory = \Mockery::mock(\App\Services\Atlas\Dyna\DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        $events = [];
        (new \App\Services\Atlas\Dyna\DynaOrchestratorService(app(DynaToolRegistry::class), $factory))
            ->replyStreaming($admin, $conversation, 'open dyna access', null, function ($t, $d) use (&$events) {
                $events[$t][] = $d;
            });

        $this->assertSame(route('dyna-access.index'), $events['navigate'][0]['url']);
    }
}
