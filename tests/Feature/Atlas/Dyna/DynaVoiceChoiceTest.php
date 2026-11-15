<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DynaVoiceChoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dyna.realtime.secret' => 's3cret', 'dyna.realtime.url' => 'wss://voice.example/ws']);
    }

    private function member(): User
    {
        $u = User::factory()->create();
        DynaAccessOverride::create(['user_id' => $u->id, 'mode' => 'allow']);
        DynaUserSetting::create(['user_id' => $u->id, 'voice_enabled' => true]);

        return $u->fresh();
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    private function claims(User $user): array
    {
        $token = $this->actingAs($user)->postJson(route('dyna.web.voice.token'))->assertOk()->json('token');

        return json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
    }

    public function test_the_default_voice_is_the_calm_female_one_and_is_listed_with_its_description(): void
    {
        $this->assertSame('tiffany', app(DynaAccess::class)->voiceId($this->member()));
        $this->assertSame('tiffany', config('dyna.default_voice'));
        $this->assertArrayHasKey('tiffany', config('dyna.voices'));
        $this->assertStringContainsString('female', strtolower(config('dyna.voices.tiffany')));
    }

    public function test_voice_choice_resolves_person_then_master_default_then_built_in_default(): void
    {
        $user = $this->member();
        $access = app(DynaAccess::class);

        DynaSetting::put('default_voice_id', 'amy');
        $this->assertSame('amy', $access->voiceId($user));

        DynaUserSetting::where('user_id', $user->id)->update(['voice_id' => 'olivia']);
        $this->assertSame('olivia', $access->voiceId($user->fresh()));

        // A value that is not on the list (removed later, or tampered with) falls back instead of reaching the gateway.
        DynaUserSetting::where('user_id', $user->id)->update(['voice_id' => 'not-a-voice']);
        $this->assertSame('amy', $access->voiceId($user->fresh()));
    }

    public function test_the_voice_token_carries_the_chosen_voice(): void
    {
        $user = $this->member();
        $this->assertSame('tiffany', $this->claims($user)['vc']);

        DynaUserSetting::where('user_id', $user->id)->update(['voice_id' => 'kiara']);
        $this->assertSame('kiara', $this->claims($user->fresh())['vc']);
    }

    public function test_a_person_can_pick_their_own_voice_but_only_from_the_list(): void
    {
        $user = $this->member();

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['voice_id' => 'amy'])->assertOk()->assertJson(['voice_id' => 'amy']);
        $this->assertSame('amy', DynaUserSetting::where('user_id', $user->id)->value('voice_id'));

        $this->actingAs($user)->patchJson(route('dyna.web.preferences'), ['voice_id' => 'darth'])->assertStatus(422);
    }

    public function test_the_administrator_sets_the_master_default_and_each_persons_voice(): void
    {
        $admin = $this->admin();
        $target = $this->member();

        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => true, 'default_voice_id' => 'olivia'])->assertRedirect();
        $this->assertSame('olivia', DynaSetting::get('default_voice_id'));

        $this->actingAs($admin)->patch(route('dyna-access.settings.update', $target), ['voice_id' => 'matthew'])->assertRedirect();
        $this->assertSame('matthew', DynaUserSetting::where('user_id', $target->id)->value('voice_id'));

        $this->actingAs($admin)->patch(route('dyna-access.settings.update', $target), ['voice_id' => ''])->assertRedirect(); // back to the default
        $this->assertNull(DynaUserSetting::where('user_id', $target->id)->value('voice_id'));

        $this->actingAs($admin)->patch(route('dyna-access.global.update'), ['enabled' => true, 'default_daily_cap' => 30, 'default_voice_enabled' => true, 'default_voice_id' => 'bad'])->assertSessionHasErrors('default_voice_id');
    }

    public function test_pages_tell_the_panel_the_voice_choices(): void
    {
        $props = $this->actingAs($this->member())->get(route('dashboard'))->viewData('page')['props']['dyna'];

        $this->assertSame('tiffany', $props['voice_id']);
        $this->assertArrayHasKey('amy', $props['voices']);
    }
}
