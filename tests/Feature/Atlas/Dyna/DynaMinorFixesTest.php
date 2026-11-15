<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaMessage;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\AuditLogPresenter;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/** The minor findings from the final review. */
class DynaMinorFixesTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $user = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);

        return $user->fresh();
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    public function test_a_refused_question_does_not_leave_an_empty_chat_behind(): void
    {
        $user = $this->member();
        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 0]);

        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['message' => 'hi'])->assertStatus(429);
        $this->actingAs($user)->post(route('dyna.web.stream'), ['message' => 'hi'])->streamedContent();
        $this->actingAs($user)->postJson('/api/dyna/chat', ['message' => 'hi']);

        $this->assertSame(0, DynaConversation::where('user_id', $user->id)->count());
    }

    public function test_a_zero_limit_is_explained_as_such_not_as_a_midnight_reset(): void
    {
        $user = $this->member();
        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 0]);

        $this->actingAs($user)->postJson(route('dyna.web.chat'), ['message' => 'hi'])
            ->assertStatus(429)->assertJsonFragment(['message' => 'Your Dyna limit is 0 questions a day. Ask an administrator if you need Dyna.']);
    }

    public function test_a_chat_continued_today_moves_to_the_top_of_the_history(): void
    {
        $user = $this->member();
        $c = DynaConversation::create(['user_id' => $user->id]);
        DB::table('dyna_conversations')->where('id', $c->id)->update(['updated_at' => now()->subDays(20)]);
        DynaMessage::create(['dyna_conversation_id' => $c->id, 'role' => 'user', 'content' => 'old', 'created_at' => now()->subDays(20)]);
        DynaMessage::create(['dyna_conversation_id' => $c->id, 'role' => 'assistant', 'content' => 'old answer', 'created_at' => now()->subDays(20)]);

        $bedrock = Mockery::mock(BedrockRuntimeClient::class);
        $bedrock->shouldReceive('converse')->once()->andReturn(new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'ok']]]], 'stopReason' => 'end_turn']));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($bedrock);

        (new DynaOrchestratorService(new DynaToolRegistry([]), $factory))->reply($user, $c->fresh(), 'a follow-up');

        $this->assertTrue($c->fresh()->updated_at->isToday());
    }

    public function test_the_briefing_reports_whether_it_is_turned_on_so_it_can_be_turned_back_on(): void
    {
        $this->app->bind(ApprovalInboxService::class, fn () => new class { public function totalPendingCount(): int { return 2; } });
        $user = $this->member();

        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertJsonPath('enabled', true);

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => false])->assertOk();
        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertJsonPath('enabled', false)->assertJsonPath('visible', false);
    }

    public function test_the_admin_page_reads_the_master_switch_once_not_once_per_employee(): void
    {
        $admin = $this->admin();
        User::factory()->count(25)->create();

        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('dyna-access.index'))->assertOk();
        $settingsQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `dyna_settings`'))->count();

        // A handful for the page's own settings; before the fix it was one extra per employee (25 here).
        $this->assertLessThanOrEqual(10, $settingsQueries, "dyna_settings was queried {$settingsQueries} times");
    }

    public function test_access_granted_until_a_date_lasts_through_that_whole_day(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create();
        $this->travelTo(Carbon::parse('2026-11-16 09:00', 'Asia/Manila'));

        $this->actingAs($admin)->post(route('dyna-access.access.set', $target), ['mode' => 'allow', 'expires_at' => '2026-11-20'])->assertRedirect();

        $override = DynaAccessOverride::where('user_id', $target->id)->first();
        $this->travelTo(Carbon::parse('2026-11-20 23:00', 'Asia/Manila'));
        $this->assertTrue($override->fresh()->isActive(), 'still active late on the last day');
        $this->travelTo(Carbon::parse('2026-11-21 00:30', 'Asia/Manila'));
        $this->assertFalse($override->fresh()->isActive(), 'over the next day');
    }

    public function test_a_voice_session_start_has_a_readable_audit_phrase(): void
    {
        $this->assertArrayHasKey('dyna.voice.started', AuditLogPresenter::PHRASES);
    }

    public function test_the_voice_token_carries_the_administrators_session_limit(): void
    {
        config(['dyna.realtime.secret' => 's3cret', 'dyna.realtime.url' => 'wss://voice.example/ws']);
        \App\Models\Atlas\DynaSetting::put('voice_max_session_minutes', 12);
        $user = $this->member();
        DynaUserSetting::create(['user_id' => $user->id, 'voice_enabled' => true]);

        $token = $this->actingAs($user)->postJson(route('dyna.web.voice.token'))->assertOk()->json('token');
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);

        $this->assertSame(12, $claims['mx']);
    }
}
