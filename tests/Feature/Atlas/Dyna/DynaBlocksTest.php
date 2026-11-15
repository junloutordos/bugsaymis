<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaConversation;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaPromptBuilder;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    private function cardTool(): DynaTool
    {
        return new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array
            {
                return [
                    'total' => 42,
                    'ui' => [['type' => 'table', 'title' => 'Headcount', 'columns' => [['key' => 'd', 'label' => 'Division']], 'rows' => [['d' => 'CID']]], ['type' => 'metrics', 'items' => [['label' => 'Total', 'value' => '42']]]],
                ];
            }
        };
    }

    /** @return array{0:array,1:object,2:array} [events, message, what the model was sent as tool result] */
    private function runWith(DynaTool $tool, bool $stream = true): array
    {
        $admin = $this->admin();
        $conversation = DynaConversation::create(['user_id' => $admin->id]);

        $toolTurn = [
            ['contentBlockStart' => ['contentBlockIndex' => 0, 'start' => ['toolUse' => ['toolUseId' => 't1', 'name' => $tool->name()]]]],
            ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['toolUse' => ['input' => '{}']]]],
            ['messageStop' => ['stopReason' => 'tool_use']],
        ];
        $final = [['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['text' => 'We have 42 people.']]], ['messageStop' => ['stopReason' => 'end_turn']]];

        $toolResultSeen = null;
        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->twice()->andReturnUsing(function (array $args) use (&$toolResultSeen, $toolTurn, $final) {
            static $call = 0;
            $call++;
            if ($call === 2) {
                $toolResultSeen = collect($args['messages'])->last()['content'][0]['toolResult']['content'][0]['json'];
            }

            return new Result(['stream' => new \ArrayIterator($call === 1 ? $toolTurn : $final)]);
        });
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        $events = [];
        $message = (new DynaOrchestratorService(new DynaToolRegistry([$tool]), $factory))
            ->replyStreaming($admin, $conversation, 'headcount?', null, function ($t, $d) use (&$events) { $events[] = [$t, $d]; });

        return [$events, $message, $toolResultSeen, $admin, $conversation];
    }

    public function test_cards_from_a_tool_are_emitted_stored_and_hidden_from_the_model(): void
    {
        [$events, $message, $seen] = $this->runWith($this->cardTool());

        $blocks = array_values(array_map(fn ($e) => $e[1], array_filter($events, fn ($e) => $e[0] === 'block')));
        $this->assertSame(['table', 'metrics'], array_column($blocks, 'type'));

        $this->assertSame(['table', 'metrics'], array_column($message->fresh()->blocks, 'type'));

        $this->assertArrayNotHasKey('ui', $seen, 'the model must not be fed the card payload');
        $this->assertSame(42, $seen['total']);
        $this->assertStringContainsString('table, metrics', $seen['shown_to_user']);
        $this->assertStringContainsString('Do not repeat', $seen['shown_to_user']);
    }

    public function test_the_conversation_endpoint_returns_stored_blocks(): void
    {
        [, $message, , $admin, $conversation] = $this->runWith($this->cardTool());
        DynaAccessOverride::create(['user_id' => $admin->id, 'mode' => 'allow']);

        $this->actingAs($admin)->getJson(route('dyna.web.conversations.show', $conversation))
            ->assertOk()->assertJsonPath('messages.1.blocks.0.type', 'table');
    }

    public function test_a_tool_without_cards_stores_no_blocks(): void
    {
        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['total' => 1]; }
        };

        [$events, $message, $seen] = $this->runWith($tool);

        $this->assertNull($message->fresh()->blocks);
        $this->assertSame([], array_filter($events, fn ($e) => $e[0] === 'block'));
        $this->assertArrayNotHasKey('shown_to_user', $seen);
    }

    public function test_the_prompt_sets_a_response_standard_for_steps_tables_and_next_steps(): void
    {
        $prompt = app(DynaPromptBuilder::class)->build($this->admin(), null);

        foreach (['numbered', 'table', 'next step', 'card was shown'] as $needle) {
            $this->assertStringContainsStringIgnoringCase($needle, $prompt);
        }
        $this->assertStringNotContainsString('natural prose', $prompt);
    }

    public function test_voice_mode_still_forbids_markdown_and_tables(): void
    {
        $voice = app(DynaPromptBuilder::class)->build($this->admin(), null, true);

        $this->assertStringContainsString('no markdown', $voice);
    }
}
