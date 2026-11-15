<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaOrchestratorServiceTest extends TestCase
{
    use RefreshDatabase;

    /** Tools are role-gated by config/dyna.php; these tests are about the tool loop, so use an Administrator. */
    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator']));

        return $user->fresh();
    }

    public function test_reply_executes_a_requested_tool_then_returns_the_models_final_answer(): void
    {
        $user = $this->administrator();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'desc'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['total_headcount' => 42]; }
        };
        $registry = new DynaToolRegistry([$tool]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['toolUse' => ['toolUseId' => 'tu_1', 'name' => 'get_headcount', 'input' => []]],
                ]]],
                'stopReason' => 'tool_use',
            ]));
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['text' => 'There are 42 active employees.'],
                ]]],
                'stopReason' => 'end_turn',
            ]));

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $answer = $orchestrator->reply($user, $conversation, 'How many active employees do we have?');

        $this->assertEquals('There are 42 active employees.', $answer);
        $this->assertCount(2, $conversation->fresh()->messages);
        $assistantMessage = $conversation->fresh()->messages->last();
        $this->assertEquals('get_headcount', $assistantMessage->tool_calls[0]['name']);
        $this->assertEquals(['total_headcount' => 42], $assistantMessage->tool_calls[0]['result']);
    }

    public function test_reply_does_not_duplicate_the_current_user_message_in_the_bedrock_history(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $registry = new DynaToolRegistry([]);

        $capturedArgs = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturnUsing(function (array $args) use (&$capturedArgs) {
                $capturedArgs = $args;

                return new Result([
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        ['text' => 'Hi there!'],
                    ]]],
                    'stopReason' => 'end_turn',
                ]);
            });

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $orchestrator->reply($user, $conversation, 'Hello Dyna');

        $userMessages = array_filter($capturedArgs['messages'], fn ($m) => $m['role'] === 'user');
        $this->assertCount(1, $userMessages, 'The current user message should appear exactly once, not duplicated.');
    }

    public function test_reply_strips_thinking_tags_amazon_nova_inlines_into_its_text_output(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $registry = new DynaToolRegistry([]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['text' => "<thinking> The user says hello, I should greet them back. </thinking>\nHello! How can I help?"],
                ]]],
                'stopReason' => 'end_turn',
            ]));

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $answer = $orchestrator->reply($user, $conversation, 'Hello');

        $this->assertEquals('Hello! How can I help?', $answer);
        $this->assertEquals('Hello! How can I help?', $conversation->fresh()->messages->last()->content);
    }

    public function test_reply_strips_an_unclosed_thinking_tag_left_by_a_truncated_response(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $registry = new DynaToolRegistry([]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['text' => '<thinking> The user is asking about headcount, let me figure out which'],
                ]]],
                'stopReason' => 'max_tokens',
            ]));

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $answer = $orchestrator->reply($user, $conversation, 'How many teaching staff?');

        $this->assertStringNotContainsString('<thinking>', $answer);
        $this->assertStringNotContainsString('let me figure out which', $answer);
        $this->assertNotEmpty($answer);
    }

    public function test_reply_normalizes_an_empty_toolUse_input_before_replaying_it_as_history(): void
    {
        $user = $this->administrator();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_attention_items'; }
            public function description(): string { return 'desc'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => (object) []]; }
            public function execute(User $user, array $input): array { return []; }
        };
        $registry = new DynaToolRegistry([$tool]);

        $capturedSecondCallArgs = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                // Simulates how the AWS SDK decodes Bedrock's {} for a zero-arg tool call —
                // PHP's json_decode(..., true) can't distinguish {} from [], so an empty
                // "input" comes back as a plain array here, same as our own tool outputs did.
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['toolUse' => ['toolUseId' => 'tu_1', 'name' => 'get_attention_items', 'input' => []]],
                ]]],
                'stopReason' => 'tool_use',
            ]))
            ->ordered();
        $bedrock->shouldReceive('converse')
            ->once()
            ->ordered()
            ->andReturnUsing(function (array $args) use (&$capturedSecondCallArgs) {
                $capturedSecondCallArgs = $args;

                return new Result([
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        ['text' => 'Nothing needs your attention right now.'],
                    ]]],
                    'stopReason' => 'end_turn',
                ]);
            });

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $orchestrator->reply($user, $conversation, 'Anything need my attention?');

        $replayedAssistantContent = $capturedSecondCallArgs['messages'][1]['content'];
        $replayedInput = $replayedAssistantContent[0]['toolUse']['input'];

        $this->assertEquals('{}', json_encode($replayedInput));
    }

    public function test_reply_includes_todays_date_in_the_system_prompt(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $registry = new DynaToolRegistry([]);

        $capturedArgs = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturnUsing(function (array $args) use (&$capturedArgs) {
                $capturedArgs = $args;

                return new Result([
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        ['text' => 'Sure, one moment.'],
                    ]]],
                    'stopReason' => 'end_turn',
                ]);
            });

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $orchestrator->reply($user, $conversation, 'How many gate scans today?');

        $this->assertStringContainsString(now()->toDateString(), $capturedArgs['system'][0]['text']);
    }

    public function test_reply_surfaces_a_caught_tool_error_to_the_model_as_a_tool_result(): void
    {
        $user = $this->administrator();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'desc'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { throw new \RuntimeException('DB timeout'); }
        };
        $registry = new DynaToolRegistry([$tool]);

        $capturedSecondCallArgs = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturn(new Result([
                'output' => ['message' => ['role' => 'assistant', 'content' => [
                    ['toolUse' => ['toolUseId' => 'tu_1', 'name' => 'get_headcount', 'input' => []]],
                ]]],
                'stopReason' => 'tool_use',
            ]))
            ->ordered();
        $bedrock->shouldReceive('converse')
            ->once()
            ->ordered()
            ->andReturnUsing(function (array $args) use (&$capturedSecondCallArgs) {
                $capturedSecondCallArgs = $args;

                return new Result([
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        ['text' => "I couldn't retrieve the headcount right now."],
                    ]]],
                    'stopReason' => 'end_turn',
                ]);
            });

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $answer = $orchestrator->reply($user, $conversation, 'How many active employees do we have?');

        $toolResultContent = $capturedSecondCallArgs['messages'][2]['content'][0]['toolResult']['content'][0]['json'];
        $this->assertEquals(['error' => 'This data could not be retrieved right now.'], $toolResultContent);
        $this->assertEquals("I couldn't retrieve the headcount right now.", $answer);
    }

    public function test_system_prompt_instructs_conversational_tone_and_tool_error_handling(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $registry = new DynaToolRegistry([]);

        $capturedArgs = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')
            ->once()
            ->andReturnUsing(function (array $args) use (&$capturedArgs) {
                $capturedArgs = $args;

                return new Result([
                    'output' => ['message' => ['role' => 'assistant', 'content' => [
                        ['text' => 'Sure, one moment.'],
                    ]]],
                    'stopReason' => 'end_turn',
                ]);
            });

        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService($registry, $clientFactory);

        $orchestrator->reply($user, $conversation, 'Hello');

        $systemText = $capturedArgs['system'][0]['text'];
        $this->assertStringContainsString('error', $systemText);
        $this->assertStringContainsString('briefing a colleague', $systemText);
    }

    public function test_reply_only_offers_the_model_tools_the_user_may_use(): void
    {
        $staff = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $staff->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['n' => 1]; }
        };

        $capturedArgs = null;
        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturnUsing(function (array $args) use (&$capturedArgs) {
            $capturedArgs = $args;

            return new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]], 'stopReason' => 'end_turn']);
        });
        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([$tool]), $clientFactory))->reply($staff, $conversation, 'headcount?');

        $this->assertArrayNotHasKey('toolConfig', $capturedArgs);
    }

    public function test_reply_passes_page_context_into_the_system_prompt(): void
    {
        $user = $this->administrator();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $capturedArgs = null;
        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturnUsing(function (array $args) use (&$capturedArgs) {
            $capturedArgs = $args;

            return new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]], 'stopReason' => 'end_turn']);
        });
        $clientFactory = Mockery::mock(DynaBedrockClientFactory::class);
        $clientFactory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([]), $clientFactory))
            ->reply($user, $conversation, 'why is this red?', ['route' => 'hr.leave.index', 'title' => 'Leave Applications', 'facts' => []]);

        $this->assertStringContainsString('Leave Applications', $capturedArgs['system'][0]['text']);
    }
}
