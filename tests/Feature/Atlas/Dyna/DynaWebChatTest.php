<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaMessage;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaCapReachedException;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaWebChatTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);

        return $user->fresh();
    }

    private function assistantMessage(DynaConversation $c, string $text): DynaMessage
    {
        return DynaMessage::create(['dyna_conversation_id' => $c->id, 'role' => 'assistant', 'content' => $text, 'created_at' => now()]);
    }

    public function test_employee_without_access_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dyna.web.index'))->assertForbidden();
        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['message' => 'hi'])->assertForbidden();
        $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'hi'])->assertForbidden();
    }

    public function test_index_renders_the_page_with_history_and_settings(): void
    {
        $user = $this->member();
        DynaConversation::create(['user_id' => $user->id, 'title' => 'Leave question']);
        DynaConversation::create(['user_id' => User::factory()->create()->id, 'title' => 'Someone elses']);

        $response = $this->actingAs($user)->get(route('dyna.web.index'))->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame('Atlas/Dyna', $response->viewData('page')['component']);
        $this->assertSame(['Leave question'], array_column($props['conversations'], 'title'));
        $this->assertSame('tap', $props['settings']['confirm_mode']);
        $this->assertNotEmpty($props['suggested']);
    }

    public function test_chat_json_creates_a_conversation_and_returns_the_answer(): void
    {
        $user = $this->member();
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('reply')->once()->andReturn('Hello there.'));

        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['message' => 'Hello'])
            ->assertOk()->assertJsonStructure(['conversation_id', 'answer']);
        $this->assertDatabaseHas('dyna_conversations', ['user_id' => $user->id]);
    }

    public function test_chat_rejects_another_users_conversation(): void
    {
        $user = $this->member();
        $other = DynaConversation::create(['user_id' => User::factory()->create()->id]);

        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['conversation_id' => $other->id, 'message' => 'hi'])->assertNotFound();
    }

    public function test_chat_validates_page_context_shape(): void
    {
        $user = $this->member();

        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['message' => 'hi', 'page_context' => ['title' => str_repeat('x', 500)]])
            ->assertStatus(422);
    }

    public function test_stream_sends_conversation_token_and_done_events(): void
    {
        $user = $this->member();
        $this->mock(DynaOrchestratorService::class, function ($m) {
            $m->shouldReceive('replyStreaming')->once()->andReturnUsing(function ($u, $conv, $msg, $ctx, $emit) {
                $emit('tool_start', ['name' => 'search_help']);
                $emit('tool_end', ['name' => 'search_help']);
                $emit('token', ['text' => 'Open Leave Applications.']);

                return DynaMessage::create(['dyna_conversation_id' => $conv->id, 'role' => 'assistant', 'content' => 'Open Leave Applications.', 'created_at' => now()]);
            });
        });

        $response = $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'how do I file leave?']);
        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', $response->headers->get('Content-Type'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));

        $body = $response->streamedContent();
        $this->assertStringContainsString("event: conversation\n", $body);
        $this->assertStringContainsString("event: tool_start\n", $body);
        $this->assertStringContainsString("event: token\ndata: {\"text\":\"Open Leave Applications.\"}", $body);
        $this->assertMatchesRegularExpression('/event: done\ndata: \{"message_id":\d+\}/', $body);
    }

    public function test_stream_reports_the_daily_cap_as_an_error_event_not_a_500(): void
    {
        $user = $this->member();
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('replyStreaming')->andThrow(new DynaCapReachedException("You've reached today's Dyna limit (30 questions). It resets at midnight.")));

        $response = $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'hi']);

        $response->assertOk();
        $this->assertStringContainsString("event: error\ndata: {\"message\":\"You've reached today's Dyna limit", $response->streamedContent());
    }

    public function test_stream_turns_an_unexpected_failure_into_a_friendly_error_event(): void
    {
        $user = $this->member();
        $this->mock(DynaOrchestratorService::class, fn ($m) => $m->shouldReceive('replyStreaming')->andThrow(new \RuntimeException('bedrock down: secret details')));

        $body = $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'hi'])->streamedContent();

        $this->assertStringContainsString("Dyna couldn't answer right now", $body);
        $this->assertStringNotContainsString('secret details', $body);
    }

    public function test_conversations_show_rename_and_delete_are_owner_only(): void
    {
        $user = $this->member();
        $mine = DynaConversation::create(['user_id' => $user->id, 'title' => 'Mine']);
        $this->assistantMessage($mine, 'Hi');
        $theirs = DynaConversation::create(['user_id' => User::factory()->create()->id, 'title' => 'Theirs']);

        $this->actingAs($user)->getJson(route('dyna.web.conversations.show', $mine))->assertOk()->assertJsonPath('messages.0.content', 'Hi');
        $this->actingAs($user)->getJson(route('dyna.web.conversations.show', $theirs))->assertNotFound();

        $this->actingAs($user)->patchJson(route('dyna.web.conversations.rename', $mine), ['title' => 'Renamed'])->assertOk();
        $this->assertDatabaseHas('dyna_conversations', ['id' => $mine->id, 'title' => 'Renamed']);
        $this->actingAs($user)->patchJson(route('dyna.web.conversations.rename', $theirs), ['title' => 'x'])->assertNotFound();

        $this->actingAs($user)->deleteJson(route('dyna.web.conversations.destroy', $theirs))->assertNotFound();
        $this->actingAs($user)->deleteJson(route('dyna.web.conversations.destroy', $mine))->assertOk();
        $this->assertDatabaseMissing('dyna_conversations', ['id' => $mine->id]);
    }

    public function test_feedback_is_saved_once_per_message_and_can_change(): void
    {
        $user = $this->member();
        $conv = DynaConversation::create(['user_id' => $user->id]);
        $msg = $this->assistantMessage($conv, 'Answer');

        $this->actingAs($user)->postJson(route('dyna.web.feedback', $msg), ['rating' => 'up'])->assertOk();
        $this->actingAs($user)->postJson(route('dyna.web.feedback', $msg), ['rating' => 'down'])->assertOk();

        $this->assertSame(1, \DB::table('dyna_feedback')->where('dyna_message_id', $msg->id)->count());
        $this->assertDatabaseHas('dyna_feedback', ['dyna_message_id' => $msg->id, 'user_id' => $user->id, 'rating' => 'down']);
    }

    public function test_feedback_on_someone_elses_message_is_refused(): void
    {
        $user = $this->member();
        $conv = DynaConversation::create(['user_id' => User::factory()->create()->id]);
        $msg = $this->assistantMessage($conv, 'Answer');

        $this->actingAs($user)->postJson(route('dyna.web.feedback', $msg), ['rating' => 'up'])->assertNotFound();
    }
}
