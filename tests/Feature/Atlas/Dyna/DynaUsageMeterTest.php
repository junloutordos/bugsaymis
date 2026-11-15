<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Atlas\DynaUsage;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaCapReachedException;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\DynaUsageMeter;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class DynaUsageMeterTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('dyna_usage', ['user_id', 'date', 'questions', 'input_tokens', 'output_tokens', 'est_cost_usd']));
        $this->assertTrue(Schema::hasColumns('dyna_feedback', ['user_id', 'dyna_message_id', 'rating']));
    }

    public function test_record_accumulates_per_day_and_computes_cost_from_config(): void
    {
        config(['dyna.pricing' => ['input_per_million' => 3.0, 'output_per_million' => 15.0]]);
        $user = User::factory()->create();
        $meter = app(DynaUsageMeter::class);

        $meter->record($user, 1_000_000, 100_000, 1);
        $meter->record($user, 0, 100_000, 0);

        $row = DynaUsage::where('user_id', $user->id)->whereDate('date', today())->first();
        $this->assertSame(1, $row->questions);
        $this->assertSame(1_000_000, $row->input_tokens);
        $this->assertSame(200_000, $row->output_tokens);
        $this->assertEqualsWithDelta(3.0 + 3.0, (float) $row->est_cost_usd, 0.0001);

        $this->travel(1)->days();
        $meter->record($user, 10, 10, 1);
        $this->assertSame(2, DynaUsage::where('user_id', $user->id)->count());
    }

    public function test_cap_is_enforced_and_zero_blocks(): void
    {
        $user = User::factory()->create();
        $meter = app(DynaUsageMeter::class);

        $meter->assertCanAsk($user); // default cap 30, nothing used

        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 2]);
        $meter->record($user->fresh(), 0, 0, 2);

        try {
            $meter->assertCanAsk($user->fresh());
            $this->fail('expected the cap to block');
        } catch (DynaCapReachedException $e) {
            $this->assertStringContainsString("You've reached today's Dyna limit (2 questions)", $e->getMessage());
        }

        DynaUserSetting::where('user_id', $user->id)->update(['daily_cap' => 0]);
        $this->expectException(DynaCapReachedException::class);
        $meter->assertCanAsk($user->fresh());
    }

    public function test_orchestrator_refuses_at_the_cap_without_calling_bedrock(): void
    {
        $user = User::factory()->create();
        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 0]);
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldNotReceive('converse');
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        $this->expectException(DynaCapReachedException::class);
        (new DynaOrchestratorService(new DynaToolRegistry([]), $factory))->reply($user->fresh(), $conversation, 'hi');
    }

    public function test_orchestrator_records_the_question_and_token_usage(): void
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturn(new Result([
            'output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]],
            'stopReason' => 'end_turn',
            'usage' => ['inputTokens' => 1200, 'outputTokens' => 300],
        ]));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([]), $factory))->reply($user, $conversation, 'hi');

        $row = DynaUsage::where('user_id', $user->id)->first();
        $this->assertSame(1, $row->questions);
        $this->assertSame(1200, $row->input_tokens);
        $this->assertSame(300, $row->output_tokens);
    }

    public function test_api_chat_answers_429_with_the_limit_message_at_the_cap(): void
    {
        $user = User::factory()->create();
        \App\Models\Atlas\DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 0]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/dyna/chat', ['message' => 'hi'])
            ->assertStatus(429)
            ->assertJsonFragment(['message' => 'Your Dyna limit is 0 questions a day. Ask an administrator if you need Dyna.']);
    }
}
