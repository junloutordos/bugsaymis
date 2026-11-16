<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaPrivacy;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DynaPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_details_are_withheld_from_the_model_in_voice_but_kept_for_text(): void
    {
        $privacy = new DynaPrivacy();
        $out = ['below_passing' => 3, 'pii' => ['students' => [['name' => 'Juan Dela Cruz', 'lrn' => '136582410012']]]];

        $voice = $privacy->forModel($out, true);
        $this->assertArrayNotHasKey('pii', $voice);
        $this->assertSame(3, $voice['below_passing']);
        $this->assertStringContainsString('screen', $voice['privacy']);

        $this->assertArrayHasKey('pii', $privacy->forModel($out, false));
    }

    public function test_it_collects_private_values_from_pii_and_from_private_card_columns(): void
    {
        $privacy = new DynaPrivacy();
        $values = $privacy->collect(
            ['pii' => ['students' => [['name' => 'Juan Dela Cruz', 'lrn' => '136582410012']]]],
            [['type' => 'table', 'columns' => [['key' => 'name', 'label' => 'Student', 'private' => true], ['key' => 'grade', 'label' => 'Grade']], 'rows' => [['name' => 'Maria Santos', 'grade' => 71]]]],
        );

        $this->assertContains('Juan Dela Cruz', $values);
        $this->assertContains('136582410012', $values);
        $this->assertContains('Maria Santos', $values);
        $this->assertNotContains('71', $values);
    }

    public function test_scrub_replaces_names_in_any_case_and_partial_form_and_ids_but_leaves_aggregates(): void
    {
        $privacy = new DynaPrivacy();
        $values = ['Juan Dela Cruz', '136582410012'];

        $text = 'The average is 84. JUAN DELA CRUZ has 71, so Juan is below passing, LRN 136582410012. Cruz should see the adviser.';
        $clean = $privacy->scrub($text, $values);

        $this->assertStringNotContainsStringIgnoringCase('juan', $clean);
        $this->assertStringNotContainsStringIgnoringCase('cruz', $clean);
        $this->assertStringNotContainsString('136582410012', $clean);
        $this->assertStringContainsString('The average is 84.', $clean);
        $this->assertStringContainsString('shown on screen', $clean);
    }

    public function test_scrub_does_not_mangle_ordinary_words_and_does_nothing_with_no_private_values(): void
    {
        $privacy = new DynaPrivacy();

        $this->assertSame('Twelve students are below 75.', $privacy->scrub('Twelve students are below 75.', []));
        $this->assertSame('Grade 7 students are present.', $privacy->scrub('Grade 7 students are present.', ['Ana Lim']));
    }

    public function test_sections_a_tool_marks_private_are_withheld_from_voice_and_collected(): void
    {
        $privacy = new DynaPrivacy();
        $out = ['name' => 'Ana Reyes', 'position' => 'Teacher II', 'personal_info' => ['birthdate' => '1990-05-04', 'mobile' => '09171234567'], 'private_keys' => ['personal_info']];

        $voice = $privacy->forModel($out, true);
        $this->assertArrayNotHasKey('personal_info', $voice);
        $this->assertArrayNotHasKey('private_keys', $voice);
        $this->assertSame('Teacher II', $voice['position']);

        $text = $privacy->forModel($out, false);
        $this->assertArrayHasKey('personal_info', $text);
        $this->assertArrayNotHasKey('private_keys', $text);
        $this->assertContains('09171234567', $privacy->collect($out));
    }

    private function runTurn(bool $voice): string
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $user = $user->fresh();
        $conversation = DynaConversation::create(['user_id' => $user->id]);

        $tool = new class implements DynaTool {
            public function name(): string { return 'get_headcount'; }
            public function description(): string { return 'd'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
            public function execute(User $user, array $input): array
            {
                return ['below_passing' => 1, 'pii' => ['students' => [['name' => 'Juan Dela Cruz']]],
                    'ui' => [['type' => 'table', 'title' => 'T', 'columns' => [['key' => 'name', 'label' => 'Student', 'private' => true]], 'rows' => [['name' => 'Juan Dela Cruz']]]]];
            }
        };

        $captured = [];
        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturn(new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['toolUse' => ['toolUseId' => 't1', 'name' => 'get_headcount', 'input' => []]]]]], 'stopReason' => 'tool_use']));
        $bedrock->shouldReceive('converse')->once()->andReturnUsing(function (array $args) use (&$captured) {
            $captured = $args;

            return new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'Juan Dela Cruz is below passing.']]]], 'stopReason' => 'end_turn']);
        });
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        $orchestrator = new DynaOrchestratorService(new DynaToolRegistry([$tool]), $factory);
        $message = (new \ReflectionMethod($orchestrator, 'run'))->invoke($orchestrator, $user, $conversation, 'who is failing?', null, null, $voice);
        $this->lastCaptured = json_encode($captured);

        return $message->content;
    }

    public array|string $lastCaptured = '';

    public function test_a_voice_answer_never_contains_the_students_name_and_the_model_never_saw_it(): void
    {
        $content = $this->runTurn(true);

        $this->assertStringNotContainsString('Juan', $content);
        $this->assertStringNotContainsString('Dela Cruz', $content);
        $this->assertStringNotContainsString('Juan', $this->lastCaptured);
    }

    public function test_a_text_answer_keeps_the_name_because_it_is_shown_on_screen(): void
    {
        $this->assertStringContainsString('Juan Dela Cruz', $this->runTurn(false));
    }
}
