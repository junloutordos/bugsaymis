<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaMessage;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaCapReachedException;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DynaVoiceTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-realtime-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['dyna.realtime.secret' => self::SECRET, 'dyna.realtime.url' => 'wss://voice.example/ws']);
    }

    private function member(bool $voice = true): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);
        DynaUserSetting::create(['user_id' => $user->id, 'voice_enabled' => $voice]);

        return $user->fresh();
    }

    private function issue(User $user): array
    {
        return $this->actingAs($user)->postJson(route('dyna.web.voice.token'))->assertOk()->json();
    }

    /** The same check the Node gateway's auth.js performs. */
    private function verify(string $token): array
    {
        [$body, $sig] = explode('.', $token);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, self::SECRET, true)), '+/', '-_'), '=');
        $this->assertSame($expected, $sig);

        return json_decode(base64_decode(strtr($body, '-_', '+/')), true);
    }

    private function signed(array $payload, ?int $timestamp = null, string $secret = self::SECRET): array
    {
        $body = json_encode($payload);
        $ts = (string) ($timestamp ?? now()->timestamp);

        return [$body, ['X-Dyna-Timestamp' => $ts, 'X-Dyna-Signature' => hash_hmac('sha256', "{$ts}.{$body}", $secret), 'Content-Type' => 'application/json', 'Accept' => 'application/json']];
    }

    private function ask(array $payload, ?int $timestamp = null, string $secret = self::SECRET)
    {
        [$body, $headers] = $this->signed($payload, $timestamp, $secret);

        return $this->call('POST', '/api/internal/dyna/voice/ask', [], [], [], $this->transform($headers), $body);
    }

    private function transform(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $out['CONTENT_TYPE'] = 'application/json';

        return $out;
    }

    public function test_the_token_endpoint_issues_a_signed_short_lived_token_the_gateway_can_verify(): void
    {
        $user = $this->member();

        $out = $this->issue($user);
        $claims = $this->verify($out['token']);

        $this->assertSame($user->id, $claims['uid']);
        $this->assertNotEmpty($claims['sid']);
        $this->assertSame(60, $out['expires_in']);
        $this->assertEqualsWithDelta(now()->timestamp + 60, $claims['exp'], 3);
        $this->assertSame('wss://voice.example/ws', $out['url']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'dyna.voice.started', 'user_id' => $user->id]);
    }

    public function test_voice_must_be_enabled_for_the_person(): void
    {
        $this->actingAs($this->member(voice: false))->postJson(route('dyna.web.voice.token'))
            ->assertStatus(403)->assertJsonFragment(['message' => "Voice isn't turned on for your account."]);
    }

    public function test_voice_reports_when_the_gateway_is_not_configured(): void
    {
        config(['dyna.realtime.secret' => null]);

        $this->actingAs($this->member())->postJson(route('dyna.web.voice.token'))
            ->assertStatus(503)->assertJsonFragment(['message' => "Voice isn't available right now. Please use the text chat."]);
    }

    public function test_ask_runs_dyna_as_that_user_and_returns_the_answer_with_actions_and_links(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];

        $this->mock(DynaOrchestratorService::class, function ($m) use ($user) {
            $m->shouldReceive('replyStreaming')->once()->andReturnUsing(function ($u, $conv, $msg, $ctx, $emit, $voice) use ($user) {
                $this->assertSame($user->id, $u->id);
                $this->assertSame('remind me', $msg);
                $this->assertTrue($voice);
                $emit('action', ['pending_action_id' => 'abc', 'preview' => ['title' => 'T'], 'needs_confirmation' => true]);
                $emit('navigate', ['url' => '/x', 'label' => 'X']);

                return DynaMessage::create(['dyna_conversation_id' => $conv->id, 'role' => 'assistant', 'content' => 'Please confirm on screen.', 'created_at' => now()]);
            });
        });

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'remind me'])
            ->assertOk()
            ->assertJson(['answer' => 'Please confirm on screen.', 'pending_action_id' => 'abc', 'navigate' => ['url' => '/x', 'label' => 'X']]);
    }

    public function test_ask_returns_the_cards_drawn_for_the_answer_so_the_voice_screen_can_show_them(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        $table = ['type' => 'table', 'title' => 'Pending', 'columns' => ['A'], 'rows' => [['1']]];

        $this->mock(DynaOrchestratorService::class, function ($m) use ($table) {
            $m->shouldReceive('replyStreaming')->once()->andReturnUsing(function ($u, $conv, $msg, $ctx, $emit) use ($table) {
                $emit('block', $table);
                $emit('block', ['type' => 'guide', 'title' => 'Steps', 'steps' => []]);

                return DynaMessage::create(['dyna_conversation_id' => $conv->id, 'role' => 'assistant', 'content' => 'Details are on screen.', 'created_at' => now()]);
            });
        });

        $response = $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'show me'])->assertOk();
        $this->assertSame($table, $response->json('blocks.0'));
        $this->assertCount(2, $response->json('blocks'));
    }

    public function test_ask_reuses_one_conversation_per_voice_session(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        $seen = [];
        $this->mock(DynaOrchestratorService::class, function ($m) use (&$seen) {
            $m->shouldReceive('replyStreaming')->twice()->andReturnUsing(function ($u, $conv) use (&$seen) {
                $seen[] = $conv->id;

                return DynaMessage::create(['dyna_conversation_id' => $conv->id, 'role' => 'assistant', 'content' => 'ok', 'created_at' => now()]);
            });
        });

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'one'])->assertOk();
        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'two'])->assertOk();

        $this->assertSame($seen[0], $seen[1]);
        $this->assertSame('Voice chat', \App\Models\Atlas\DynaConversation::find($seen[0])->title);
    }

    public function test_ask_refuses_a_bad_signature_a_stale_timestamp_and_an_unknown_session(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        $payload = ['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'];

        $this->ask($payload, null, 'wrong-secret')->assertStatus(401);
        $this->ask($payload, now()->subMinutes(5)->timestamp)->assertStatus(401);
        $this->ask(['user_id' => $user->id, 'session_id' => 'nope', 'question' => 'hi'])->assertStatus(403);
        $this->ask(['user_id' => User::factory()->create()->id, 'session_id' => $sid, 'question' => 'hi'])->assertStatus(403);
    }

    public function test_ask_stops_working_when_access_or_voice_is_revoked_mid_session(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        DynaUserSetting::where('user_id', $user->id)->update(['voice_enabled' => false]);

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'])->assertStatus(403);

        DynaUserSetting::where('user_id', $user->id)->update(['voice_enabled' => true]);
        DynaAccessOverride::where('user_id', $user->id)->update(['mode' => 'deny']);
        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'])->assertStatus(403);
    }

    public function test_ask_reports_the_daily_cap_with_a_message_the_assistant_can_say(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('replyStreaming')->andThrow(new DynaCapReachedException("You've reached today's Dyna limit (30 questions). It resets at midnight.")));

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'])
            ->assertStatus(429)->assertJsonFragment(['message' => "You've reached today's Dyna limit (30 questions). It resets at midnight."]);
    }

    public function test_ask_validates_the_question(): void
    {
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => ''])->assertStatus(422);
        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => str_repeat('x', 4001)])->assertStatus(422);
    }

    public function test_a_voice_session_ends_when_the_administrators_time_limit_passes(): void
    {
        \App\Models\Atlas\DynaSetting::put('voice_max_session_minutes', 5);
        $user = $this->member();
        $sid = $this->verify($this->issue($user)['token'])['sid'];
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('replyStreaming')->andReturnUsing(fn ($u, $c) => DynaMessage::create(['dyna_conversation_id' => $c->id, 'role' => 'assistant', 'content' => 'ok', 'created_at' => now()])));

        $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'])->assertOk();

        Carbon::setTestNow(now()->addMinutes(8));
        try {
            $this->ask(['user_id' => $user->id, 'session_id' => $sid, 'question' => 'hi'], now()->timestamp)->assertStatus(403);
        } finally {
            Carbon::setTestNow();
        }
    }
}
