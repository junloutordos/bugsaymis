<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaUsage;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaModelConfigTest extends TestCase
{
    use RefreshDatabase;

    private function ask(array $result = []): array
    {
        $user = User::factory()->create();
        $conversation = DynaConversation::create(['user_id' => $user->id]);
        $sent = null;

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturnUsing(function (array $args) use (&$sent, $result) {
            $sent = $args;

            return new Result($result + ['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]], 'stopReason' => 'end_turn']);
        });
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([]), $factory))->reply($user, $conversation, 'hi');

        return [$sent, $user];
    }

    public function test_dyna_uses_its_own_model_when_one_is_set(): void
    {
        config(['services.bedrock.inference_profile_id' => 'amazon.nova-pro-v1:0', 'services.bedrock.dyna_model_id' => 'us.openai.gpt-6-sol']);

        [$sent] = $this->ask();

        $this->assertSame('us.openai.gpt-6-sol', $sent['modelId']);
    }

    public function test_dyna_falls_back_to_the_shared_model_when_no_dyna_model_is_set(): void
    {
        config(['services.bedrock.inference_profile_id' => 'amazon.nova-pro-v1:0', 'services.bedrock.dyna_model_id' => null]);

        [$sent] = $this->ask();

        $this->assertSame('amazon.nova-pro-v1:0', $sent['modelId']);
    }

    public function test_cached_input_tokens_count_towards_the_usage_ledger(): void
    {
        [, $user] = $this->ask(['usage' => ['inputTokens' => 8, 'outputTokens' => 20, 'cacheReadInputTokens' => 900, 'cacheWriteInputTokens' => 100]]);

        $row = DynaUsage::where('user_id', $user->id)->first();
        $this->assertSame(1008, $row->input_tokens);
        $this->assertSame(20, $row->output_tokens);
    }
}
