<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaMessage;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Impersonation\ImpersonationService;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\TestCase;

/** Regressions for the findings of the final whole-branch review. */
class DynaReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private function member(bool $voice = false): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        if ($voice) {
            DynaUserSetting::create(['user_id' => $user->id, 'voice_enabled' => true]);
        }

        return $user->fresh();
    }

    /** A real "view as": an Administrator starts a session as a Dyna-enabled employee, and later requests are theirs. */
    private function adminViewingAs(User $target): void
    {
        $this->seed(\Database\Seeders\ImpersonationPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->actingAs($admin)->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])->assertOk();
    }

    private function msg(DynaConversation $c, string $role, string $text): void
    {
        DynaMessage::create(['dyna_conversation_id' => $c->id, 'role' => $role, 'content' => $text, 'created_at' => now()]);
    }

    public function test_a_question_that_never_got_an_answer_is_not_replayed_to_the_model(): void
    {
        $user = $this->member();
        $c = DynaConversation::create(['user_id' => $user->id]);
        $this->msg($c, 'user', 'first question');
        $this->msg($c, 'assistant', 'first answer');
        $this->msg($c, 'user', 'interrupted question, no answer');
        $this->msg($c, 'user', 'asked again, no answer');
        $this->msg($c, 'user', 'third try that worked');
        $this->msg($c, 'assistant', 'third answer');

        $sent = null;
        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturnUsing(function (array $args) use (&$sent) {
            $sent = $args['messages'];

            return new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]], 'stopReason' => 'end_turn']);
        });
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([]), $factory))->reply($user, $c, 'a new question');

        $roles = array_column($sent, 'role');
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], $roles, 'Bedrock needs strictly alternating roles');
        $this->assertSame('third try that worked', $sent[2]['content'][0]['text']);
        $this->assertSame('a new question', $sent[4]['content'][0]['text']);
    }

    public function test_a_tool_name_the_model_invented_comes_back_as_an_error_result_not_an_exception(): void
    {
        $user = $this->member();

        $out = (new DynaToolRegistry([]))->execute('totally_made_up', [], $user);

        $this->assertSame(['error' => "I don't have a tool called totally_made_up."], $out);
    }

    public function test_the_stream_keeps_running_if_the_browser_disconnects_so_the_answer_is_saved(): void
    {
        $user = $this->member();
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('replyStreaming')->andReturnUsing(fn ($u, $conv) => DynaMessage::create(['dyna_conversation_id' => $conv->id, 'role' => 'assistant', 'content' => 'saved', 'created_at' => now()])));
        ignore_user_abort(false);

        $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'hi'])->streamedContent();

        $this->assertSame(1, ignore_user_abort());
    }

    public function test_logging_out_ends_the_persons_voice_session(): void
    {
        config(['dyna.realtime.secret' => 's3cret', 'dyna.realtime.url' => 'wss://voice.example/ws']);
        $user = $this->member(voice: true);
        $issued = $this->actingAs($user)->postJson(route('dyna.web.voice.token'))->assertOk()->json();
        $sid = json_decode(base64_decode(strtr(explode('.', $issued['token'])[0], '-_', '+/')), true)['sid'];
        $this->assertNotNull(\Cache::get('dyna:voice:'.$sid));

        Event::dispatch(new Logout('web', $user));

        $this->assertNull(\Cache::get('dyna:voice:'.$sid));
    }

    public function test_dyna_is_unavailable_while_an_administrator_is_viewing_as_someone(): void
    {
        $target = $this->member(voice: true);
        config(['dyna.realtime.secret' => 's3cret']);
        $this->adminViewingAs($target);

        $msg = ['message' => "Dyna isn't available while viewing as another user."];
        $this->getJson(route('dyna.web.conversations'))->assertStatus(403)->assertJsonFragment($msg);
        $this->postJson(route('dyna.web.chat'), ['message' => 'hi'])->assertStatus(403)->assertJsonFragment($msg);
        $this->postJson(route('dyna.web.voice.token'))->assertStatus(403)->assertJsonFragment($msg);
        $this->getJson(route('dyna.web.briefing'))->assertStatus(403)->assertJsonFragment($msg);
        $this->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => false])->assertStatus(403);
    }

    public function test_the_launcher_is_hidden_while_viewing_as_someone(): void
    {
        $target = $this->member();
        $this->adminViewingAs($target);

        $props = $this->get(route('dashboard'))->viewData('page')['props'];

        $this->assertSame(['allowed' => false], $props['dyna']);
    }
}
