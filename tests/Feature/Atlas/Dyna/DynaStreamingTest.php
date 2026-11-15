<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaThinkingFilter;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaStreamingTest extends TestCase
{
    use RefreshDatabase;

    public function test_thinking_filter_drops_thinking_blocks_even_when_tags_are_split_across_chunks(): void
    {
        $f = new DynaThinkingFilter();
        $out = '';
        foreach (['Hello <thi', 'nking>secret rea', 'soning</thin', 'king> world', '!'] as $chunk) {
            $out .= $f->feed($chunk);
        }
        $out .= $f->flush();

        $this->assertSame('Hello  world!', $out);
    }

    public function test_thinking_filter_passes_a_lone_angle_bracket_through(): void
    {
        $f = new DynaThinkingFilter();
        $out = $f->feed('a < b and c <').$f->flush();

        $this->assertSame('a < b and c <', $out);
    }

    public function test_thinking_filter_drops_an_unclosed_thinking_block(): void
    {
        $f = new DynaThinkingFilter();
        $out = $f->feed('Answer<thinking>cut off').$f->flush();

        $this->assertSame('Answer', $out);
    }

    private function fakeStream(array $events): Result
    {
        return new Result(['stream' => new \ArrayIterator($events)]);
    }

    private function textEvents(array $chunks, int $in = 100, int $out = 20): array
    {
        $events = [['messageStart' => ['role' => 'assistant']]];
        foreach ($chunks as $c) {
            $events[] = ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['text' => $c]]];
        }
        $events[] = ['contentBlockStop' => ['contentBlockIndex' => 0]];
        $events[] = ['messageStop' => ['stopReason' => 'end_turn']];
        $events[] = ['metadata' => ['usage' => ['inputTokens' => $in, 'outputTokens' => $out]]];

        return $events;
    }

    private function orchestrator(BedrockRuntimeClient $bedrock, array $tools = []): DynaOrchestratorService
    {
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        return new DynaOrchestratorService(new DynaToolRegistry($tools), $factory);
    }

    public function test_reply_streaming_emits_tokens_then_saves_the_assistant_message(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->once()->andReturn($this->fakeStream($this->textEvents(['There are ', '42 ', 'employees.'])));

        $events = [];
        $message = $this->orchestrator($bedrock)->replyStreaming($user, $conversation, 'How many?', null, function (string $type, array $data) use (&$events) {
            $events[] = [$type, $data];
        });

        $this->assertSame('There are 42 employees.', $message->content);
        $this->assertSame('assistant', $message->role);
        $this->assertSame(['token', 'token', 'token'], array_column($events, 0));
        $this->assertSame('There are ', $events[0][1]['text']);
        $this->assertDatabaseHas('dyna_usage', ['user_id' => $user->id, 'questions' => 1, 'input_tokens' => 100, 'output_tokens' => 20]);
    }

    public function test_reply_streaming_runs_a_tool_and_emits_tool_steps(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $admin = $admin->fresh();
        $conversation = DynaConversation::create(['user_id' => $admin->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['total' => 42]; }
        };

        $toolTurn = [
            ['messageStart' => ['role' => 'assistant']],
            ['contentBlockStart' => ['contentBlockIndex' => 0, 'start' => ['toolUse' => ['toolUseId' => 't1', 'name' => 'get_headcount']]]],
            ['contentBlockDelta' => ['contentBlockIndex' => 0, 'delta' => ['toolUse' => ['input' => '']]]],
            ['contentBlockStop' => ['contentBlockIndex' => 0]],
            ['messageStop' => ['stopReason' => 'tool_use']],
            ['metadata' => ['usage' => ['inputTokens' => 50, 'outputTokens' => 5]]],
        ];

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->twice()->andReturn($this->fakeStream($toolTurn), $this->fakeStream($this->textEvents(['42 people.'])));

        $types = [];
        $message = $this->orchestrator($bedrock, [$tool])->replyStreaming($admin, $conversation, 'headcount?', null, function (string $type, array $data) use (&$types) {
            $types[] = $type.':'.($data['name'] ?? '');
        });

        $this->assertSame('42 people.', $message->content);
        $this->assertSame(['tool_start:get_headcount', 'tool_end:get_headcount', 'token:'], $types);
        $this->assertSame('get_headcount', $message->tool_calls[0]['name']);
    }

    public function test_reply_streaming_never_leaks_thinking_text_to_the_client(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converseStream')->once()->andReturn($this->fakeStream($this->textEvents(['<thinking>plan the', ' answer</thinking>', 'Hello.'])));

        $sent = '';
        $message = $this->orchestrator($bedrock)->replyStreaming($user, $conversation, 'hi', null, function (string $type, array $data) use (&$sent) {
            if ($type === 'token') {
                $sent .= $data['text'];
            }
        });

        $this->assertSame('Hello.', $sent);
        $this->assertSame('Hello.', $message->content);
    }
}
