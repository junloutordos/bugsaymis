<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\ApprovalInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DynaBriefingEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function member(int $pending = 3): User
    {
        $this->app->bind(ApprovalInboxService::class, fn () => new class($pending) {
            public function __construct(private int $n) {}
            public function totalPendingCount(): int { return $this->n; }
        });
        $user = User::factory()->create(['name' => 'Ana Santos']);
        DynaAccessOverride::create(['user_id' => $user->id, 'mode' => 'allow']);

        return $user->fresh();
    }

    public function test_an_employee_without_dyna_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertForbidden();
        $this->actingAs($user)->postJson(route('dyna.web.briefing.seen'))->assertForbidden();
        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => false])->assertForbidden();
    }

    public function test_the_briefing_returns_the_greeting_and_signals_when_there_is_something_to_say(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 08:00', 'Asia/Manila'));
        $user = $this->member(3);

        $this->actingAs($user)->getJson(route('dyna.web.briefing'))
            ->assertOk()
            ->assertJsonPath('visible', true)
            ->assertJsonPath('greeting', 'Good morning, Ana.')
            ->assertJsonPath('signals.0.key', 'approvals')
            ->assertJsonPath('signals.0.text', 'You have 3 items waiting for your approval.');
    }

    public function test_nothing_to_say_is_not_visible_and_has_no_signals(): void
    {
        $user = $this->member(0);

        $this->actingAs($user)->getJson(route('dyna.web.briefing'))
            ->assertOk()->assertJsonPath('visible', false)->assertJsonPath('signals', []);
    }

    public function test_marking_it_seen_hides_it_for_the_rest_of_the_day_only(): void
    {
        $this->travelTo(Carbon::parse('2026-11-16 08:00', 'Asia/Manila'));
        $user = $this->member();

        $this->actingAs($user)->postJson(route('dyna.web.briefing.seen'))->assertOk()->assertJson(['ok' => true]);
        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertJsonPath('visible', false);

        $this->travelTo(Carbon::parse('2026-11-17 08:00', 'Asia/Manila'));
        $this->actingAs($user->fresh())->getJson(route('dyna.web.briefing'))->assertJsonPath('visible', true);
    }

    public function test_opting_out_and_back_in(): void
    {
        $user = $this->member();

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => false])->assertOk()->assertJson(['briefing_enabled' => false]);
        $this->assertFalse(DynaUserSetting::where('user_id', $user->id)->value('briefing_enabled'));
        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertJsonPath('visible', false);

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => true])->assertOk();
        $this->actingAs($user)->getJson(route('dyna.web.briefing'))->assertJsonPath('visible', true);
    }

    public function test_preferences_validate_the_flag_and_keep_other_settings(): void
    {
        $user = $this->member();
        DynaUserSetting::create(['user_id' => $user->id, 'daily_cap' => 7, 'confirm_mode' => 'voice']);

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => 'maybe'])->assertStatus(422);
        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['briefing_enabled' => false])->assertOk();

        $row = DynaUserSetting::where('user_id', $user->id)->first();
        $this->assertSame(7, $row->daily_cap);
        $this->assertSame('voice', $row->confirm_mode); // a person can never change their own cap or confirmation mode here
    }
}
