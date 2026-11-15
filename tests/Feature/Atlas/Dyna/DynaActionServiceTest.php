<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaPendingAction;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DynaActionServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeAction::$commits = 0;
        FakeAction::$failWith = null;
    }

    private function member(string $mode = 'tap'): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        DynaUserSetting::create(['user_id' => $user->id, 'confirm_mode' => $mode]);

        return $user->fresh();
    }

    private function register(DynaActionTool ...$tools): void
    {
        foreach ($tools as $t) {
            config(['dyna.tool_access.'.$t->name() => []]);
        }
        $this->app->instance(DynaToolRegistry::class, new DynaToolRegistry($tools));
        $this->app->forgetInstance(DynaActionService::class);
    }

    private function service(): DynaActionService
    {
        return app(DynaActionService::class);
    }

    public function test_propose_stores_a_pending_action_and_does_not_commit(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();

        $out = $tool->execute($user, ['x' => 1]);

        $this->assertTrue($out['needs_confirmation']);
        $this->assertSame('Do the thing', $out['preview']['title']);
        $this->assertSame(0, FakeAction::$commits);
        $this->assertDatabaseHas('dyna_pending_actions', ['id' => $out['pending_action_id'], 'user_id' => $user->id, 'status' => 'pending', 'tool' => 'fake_action']);
    }

    public function test_confirm_by_tap_commits_exactly_once_and_audits(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();
        $id = $tool->execute($user, ['x' => 1])['pending_action_id'];

        $first = $this->service()->confirm($user, $id, 'tap');
        $second = $this->service()->confirm($user, $id, 'tap');

        $this->assertSame('confirmed', $first['status']);
        $this->assertSame(['done' => true], $first['result']);
        $this->assertSame('confirmed', $second['status']);
        $this->assertArrayNotHasKey('result', $second);
        $this->assertSame(1, FakeAction::$commits);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.action.confirmed', 'user_id' => $user->id]);
        $audit = \App\Models\AuditLog::where('action', 'dyna.action.confirmed')->first();
        $this->assertSame('fake_action', $audit->new_values['tool']);
        $this->assertSame('tap', $audit->new_values['via']);
        $this->assertSame(['x' => 1], $audit->new_values['input']);
    }

    public function test_someone_elses_pending_action_cannot_be_confirmed(): void
    {
        $this->register($tool = new FakeAction());
        $id = $tool->execute($this->member(), [])['pending_action_id'];

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->service()->confirm($this->member(), $id, 'tap');
    }

    public function test_an_expired_action_is_refused(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();
        $id = $tool->execute($user, [])['pending_action_id'];

        Carbon::setTestNow(now()->addMinutes(11));
        try {
            $this->service()->confirm($user, $id, 'tap');
            $this->fail('expected expiry');
        } catch (DynaActionException $e) {
            $this->assertStringContainsString('expired', $e->getMessage());
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame(0, FakeAction::$commits);
    }

    public function test_always_tap_actions_refuse_a_voice_confirmation_even_in_voice_mode(): void
    {
        $this->register($tool = new FakeAction('high', true));
        $user = $this->member('voice');
        $id = $tool->execute($user, [])['pending_action_id'];

        $this->expectException(DynaActionException::class);
        $this->expectExceptionMessage('tap');
        $this->service()->confirm($user, $id, 'voice');
    }

    public function test_voice_confirmation_needs_the_voice_or_auto_setting(): void
    {
        $this->register($tool = new FakeAction());

        $tapUser = $this->member('tap');
        $id = $tool->execute($tapUser, [])['pending_action_id'];
        try {
            $this->service()->confirm($tapUser, $id, 'voice');
            $this->fail('tap-mode user must not confirm by voice');
        } catch (DynaActionException) {
        }

        $voiceUser = $this->member('voice');
        $id2 = $tool->execute($voiceUser, [])['pending_action_id'];
        $this->assertSame('confirmed', $this->service()->confirm($voiceUser, $id2, 'voice')['status']);
        $this->assertSame(1, FakeAction::$commits);
    }

    public function test_auto_mode_commits_low_risk_immediately_but_not_medium_or_always_tap(): void
    {
        $user = $this->member('auto');

        $this->register($low = new FakeAction('low'));
        $out = $low->execute($user, []);
        $this->assertTrue($out['committed']);
        $this->assertSame(1, FakeAction::$commits);
        $this->assertDatabaseHas('dyna_pending_actions', ['id' => $out['pending_action_id'], 'status' => 'confirmed', 'confirmed_via' => 'auto']);

        $this->register($medium = new FakeAction('medium'));
        $this->assertTrue($medium->execute($user, [])['needs_confirmation']);

        $this->register($lowButTap = new FakeAction('low', true));
        $this->assertTrue($lowButTap->execute($user, [])['needs_confirmation']);
        $this->assertSame(1, FakeAction::$commits);
    }

    public function test_cancel_works_and_a_cancelled_action_cannot_be_confirmed(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();
        $id = $tool->execute($user, [])['pending_action_id'];

        $this->assertSame('cancelled', $this->service()->cancel($user, $id)['status']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.action.cancelled']);

        $again = $this->service()->confirm($user, $id, 'tap');
        $this->assertSame('cancelled', $again['status']);
        $this->assertSame(0, FakeAction::$commits);
    }

    public function test_a_failing_commit_marks_the_action_failed_and_reports_the_reason(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();
        $id = $tool->execute($user, [])['pending_action_id'];
        FakeAction::$failWith = new DynaActionException('Your leave balance is too low.');

        $out = $this->service()->confirm($user, $id, 'tap');

        $this->assertSame('failed', $out['status']);
        $this->assertSame('Your leave balance is too low.', $out['error']);
        $this->assertDatabaseHas('dyna_pending_actions', ['id' => $id, 'status' => 'failed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.action.failed']);
    }

    public function test_an_unexpected_commit_error_is_hidden_from_the_user(): void
    {
        $this->register($tool = new FakeAction());
        $user = $this->member();
        $id = $tool->execute($user, [])['pending_action_id'];
        FakeAction::$failWith = new \RuntimeException('SQLSTATE secret');

        $out = $this->service()->confirm($user, $id, 'tap');

        $this->assertSame('failed', $out['status']);
        $this->assertStringNotContainsString('secret', $out['error']);
    }

    public function test_action_tools_can_never_be_named_like_a_delete(): void
    {
        $registry = new DynaToolRegistry([
            ...array_map(fn ($n) => app(DynaToolRegistry::class)->tool($n), app(DynaToolRegistry::class)->toolNames()),
        ]);

        foreach ($registry->actionTools() as $tool) {
            $this->assertDoesNotMatchRegularExpression('/delete|destroy|remove|purge/i', $tool->name(), "{$tool->name()} looks like a delete");
        }
        $this->assertTrue(true);
    }
}
