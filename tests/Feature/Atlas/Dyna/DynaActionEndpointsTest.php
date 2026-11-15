<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaConversation;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaActionEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);

        return $user->fresh();
    }

    private function pending(User $user, FakeAction $tool): string
    {
        config(['dyna.tool_access.'.$tool->name() => []]);
        $this->app->instance(DynaToolRegistry::class, new DynaToolRegistry([$tool]));
        $this->app->forgetInstance(DynaActionService::class);

        return $tool->execute($user, [])['pending_action_id'];
    }

    public function test_confirm_endpoint_commits_by_tap(): void
    {
        FakeAction::$commits = 0;
        $user = $this->member();
        $id = $this->pending($user, new FakeAction());

        $this->actingAs($user)->postJson(route('dyna.web.actions.confirm', $id), ['via' => 'tap'])
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertSame(1, FakeAction::$commits);
    }

    public function test_confirm_endpoint_refuses_voice_for_an_always_tap_action_with_a_readable_message(): void
    {
        FakeAction::$commits = 0;
        $user = $this->member();
        $id = $this->pending($user, new FakeAction('high', true));

        $this->actingAs($user)->postJson(route('dyna.web.actions.confirm', $id), ['via' => 'voice'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This one needs a tap on the confirmation card.']);
        $this->assertSame(0, FakeAction::$commits);
    }

    public function test_confirm_and_cancel_are_owner_only(): void
    {
        $owner = $this->member();
        $id = $this->pending($owner, new FakeAction());
        $other = $this->member();

        $this->actingAs($other)->postJson(route('dyna.web.actions.confirm', $id), ['via' => 'tap'])->assertNotFound();
        $this->actingAs($other)->postJson(route('dyna.web.actions.cancel', $id))->assertNotFound();
        $this->actingAs($owner)->postJson(route('dyna.web.actions.cancel', $id))->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_confirm_validates_the_via_value(): void
    {
        $user = $this->member();
        $id = $this->pending($user, new FakeAction());

        $this->actingAs($user)->postJson(route('dyna.web.actions.confirm', $id), ['via' => 'telepathy'])->assertStatus(422);
    }

    public function test_the_stream_emits_an_action_event_with_the_preview_and_links_the_conversation(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $admin = $admin->fresh();
        $conversation = DynaConversation::create(['user_id' => $admin->id]);

        $tool = new FakeAction();
        config(['dyna.tool_access.fake_action' => []]);
        $registry = new DynaToolRegistry([$tool]);
        $this->app->instance(DynaToolRegistry::class, $registry);
        $this->app->forgetInstance(DynaActionService::class);

        $toolTurn = [
            ['contentBlockStart' => ['contentBlockIndex' => 0, 'start' => ['toolUse' => ['toolUseId' => 't1', 'name' => 'fake_action']]]],
            ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['toolUse' => ['input' => '{}']]]],
            ['messageStop' => ['stopReason' => 'tool_use']],
        ];
        $final = [['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['text' => 'Please confirm.']]], ['messageStop' => ['stopReason' => 'end_turn']]];

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->twice()->andReturn(
            new Result(['stream' => new \ArrayIterator($toolTurn)]),
            new Result(['stream' => new \ArrayIterator($final)]),
        );
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        $events = [];
        (new DynaOrchestratorService($registry, $factory))->replyStreaming($admin, $conversation, 'do it', null, function ($t, $d) use (&$events) {
            $events[$t][] = $d;
        });

        $this->assertSame('Do the thing', $events['action'][0]['preview']['title']);
        $this->assertDatabaseHas('dyna_pending_actions', ['id' => $events['action'][0]['pending_action_id'], 'conversation_id' => $conversation->id]);
    }
}
