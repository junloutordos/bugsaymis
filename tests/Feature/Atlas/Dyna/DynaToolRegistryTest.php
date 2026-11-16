<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DynaToolRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_builds_bedrock_tool_config_from_registered_tools(): void
    {
        $tool = new class implements DynaTool {
            public function name(): string { return 'ping'; }
            public function description(): string { return 'Returns pong.'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { return ['pong' => true]; }
        };

        config(['dyna.tool_access.ping' => []]);
        $registry = new DynaToolRegistry([$tool]);

        $this->assertEquals([
            'tools' => [[
                'toolSpec' => [
                    'name' => 'ping',
                    'description' => 'Returns pong.',
                    'inputSchema' => ['json' => ['type' => 'object', 'properties' => (object) []]],
                ],
            ]],
        ], $registry->toBedrockToolConfig());

        $this->assertEquals(['pong' => true], $registry->execute('ping', [], User::factory()->make()));
    }

    public function test_registry_answers_an_unknown_tool_name_with_an_error_result(): void
    {
        $registry = new DynaToolRegistry([]);

        $this->assertSame(['error' => "I don't have a tool called does_not_exist."], $registry->execute('does_not_exist', [], User::factory()->make()));
    }

    public function test_registry_includes_the_new_full_profile_and_schedule_tools(): void
    {
        $registry = app(DynaToolRegistry::class);
        $config = $registry->toBedrockToolConfig();
        $names = collect($config['tools'])->pluck('toolSpec.name')->all();

        $this->assertContains('get_class_schedule', $names);
        $this->assertContains('get_employee_full_profile', $names);
        $this->assertContains('get_student_full_profile', $names);
        $this->assertContains('search_help', $names);
        $this->assertContains('explain_module', $names);
        foreach (['navigate_to_page', 'create_reminder', 'prepare_leave_application'] as $action) {
            $this->assertContains($action, $names);
        }
        $this->assertCount(51, $names);
    }

    public function test_registry_catches_a_tool_exception_logs_it_and_returns_a_structured_error(): void
    {
        Log::spy();

        $tool = new class implements DynaTool {
            public function name(): string { return 'broken_tool'; }
            public function description(): string { return 'desc'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array { throw new \RuntimeException('DB timeout'); }
        };
        config(['dyna.tool_access.broken_tool' => []]);
        $registry = new DynaToolRegistry([$tool]);

        $result = $registry->execute('broken_tool', [], User::factory()->make());

        $this->assertEquals(['error' => 'This data could not be retrieved right now.'], $result);
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn ($message, $context) => $message === 'Dyna tool execution failed' && $context['tool'] === 'broken_tool'
        );
    }

    public function test_every_tool_schema_encodes_as_valid_json_schema_objects(): void
    {
        // A PHP empty array encodes as [] and Bedrock rejects "properties": [] ("array found, object expected"),
        // which fails the WHOLE request for every question, so no registered tool may ever send one.
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'Administrator']));

        $config = app(DynaToolRegistry::class)->forUser($admin->fresh())->toBedrockToolConfig();
        $this->assertNotEmpty($config['tools']);

        foreach ($config['tools'] as $tool) {
            $json = json_encode($tool['toolSpec']['inputSchema']['json']);
            $decoded = json_decode($json);
            $this->assertSame('object', $decoded->type, $tool['toolSpec']['name']);
            $this->assertIsObject($decoded->properties ?? new \stdClass(), "{$tool['toolSpec']['name']}: properties must be a JSON object");
        }
    }
}
