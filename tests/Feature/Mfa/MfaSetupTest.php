<?php

namespace Tests\Feature\Mfa;

use App\Models\MfaTrustedDevice;
use App\Models\User;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaSetupTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    private function enrolledVerified(): array
    {
        $user = $this->employee();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $codes = $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return [$user->fresh(), $codes];
    }

    private function nextCode(User $user): string
    {
        $g = new Google2FA();

        return $g->oathTotp($user->two_factor_secret, $g->getTimestamp() + 1);
    }

    public function test_setup_page_renders_for_an_unenrolled_user_and_bounces_an_enrolled_one(): void
    {
        $this->actingAs($this->employee())->get(route('mfa.setup'))->assertOk();

        [$enrolled] = $this->enrolledVerified();
        $this->actingAs($enrolled)->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->get(route('mfa.setup'))->assertRedirect(route('dashboard'));
    }

    public function test_begin_returns_secret_and_qr_without_confirming(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->postJson(route('mfa.setup.begin'))
            ->assertOk()->assertJsonStructure(['secret', 'otpauth_uri', 'qr_svg']);

        $this->assertFalse($user->fresh()->hasMfaEnabled());
    }

    public function test_confirm_with_a_good_code_enrols_returns_ten_codes_and_verifies_the_session(): void
    {
        $user = $this->employee();
        $begin = $this->actingAs($user)->postJson(route('mfa.setup.begin'))->json();

        $response = $this->postJson(route('mfa.setup.confirm'), ['code' => (new Google2FA())->getCurrentOtp($begin['secret'])])
            ->assertOk();

        $this->assertCount(10, $response->json('recovery_codes'));
        $this->assertTrue($user->fresh()->hasMfaEnabled());
        $this->assertNotNull(session('mfa_verified_at'));
    }

    public function test_confirm_with_a_bad_code_is_422_and_changes_nothing(): void
    {
        $user = $this->employee();
        $this->actingAs($user)->postJson(route('mfa.setup.begin'));

        $this->postJson(route('mfa.setup.confirm'), ['code' => '000000'])->assertStatus(422);

        $this->assertFalse($user->fresh()->hasMfaEnabled());
    }

    public function test_double_submitted_confirm_is_rejected_cleanly_and_codes_are_shown_once(): void
    {
        $user = $this->employee();
        $begin = $this->actingAs($user)->postJson(route('mfa.setup.begin'))->json();
        $code = (new Google2FA())->getCurrentOtp($begin['secret']);

        $this->postJson(route('mfa.setup.confirm'), ['code' => $code])->assertOk();
        $this->postJson(route('mfa.setup.confirm'), ['code' => $code])->assertStatus(409);

        $this->assertSame(10, app(MfaService::class)->recoveryCodesRemaining($user->fresh()));
    }

    public function test_confirm_without_begin_is_422(): void
    {
        $this->actingAs($this->employee())->postJson(route('mfa.setup.confirm'), ['code' => '123456'])->assertStatus(422);
    }

    public function test_an_enrolled_user_cannot_begin_again(): void
    {
        [$user] = $this->enrolledVerified();

        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->postJson(route('mfa.setup.begin'))->assertStatus(409);
    }

    public function test_regenerate_requires_a_valid_code_and_invalidates_old_codes(): void
    {
        [$user, $old] = $this->enrolledVerified();
        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()]);

        $this->postJson(route('mfa.recovery.regenerate'), ['code' => '000000'])->assertStatus(422);

        $new = $this->postJson(route('mfa.recovery.regenerate'), ['code' => $this->nextCode($user->fresh())])
            ->assertOk()->json('recovery_codes');

        $this->assertCount(10, $new);
        $this->assertSame('invalid', app(MfaService::class)->verifyRecoveryCode($user->fresh(), $old[0])->reason);
    }

    public function test_devices_endpoints_need_a_verified_session(): void
    {
        [$user] = $this->enrolledVerified();

        $this->actingAs($user)->getJson(route('mfa.devices'))->assertStatus(401)->assertJson(['mfa_required' => true]);
    }

    public function test_user_can_list_and_revoke_only_their_own_devices(): void
    {
        [$user] = $this->enrolledVerified();
        [$other] = $this->enrolledVerified();
        $svc = app(TrustedDeviceService::class);
        $svc->trust($user, Request::create('/'));
        $svc->trust($other, Request::create('/'));
        $mine = MfaTrustedDevice::where('user_id', $user->id)->value('id');
        $theirs = MfaTrustedDevice::where('user_id', $other->id)->value('id');

        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()]);

        $this->getJson(route('mfa.devices'))->assertOk()->assertJsonCount(1, 'devices');
        $this->deleteJson(route('mfa.devices.destroy', $theirs))->assertOk();
        $this->assertDatabaseHas('mfa_trusted_devices', ['id' => $theirs]);
        $this->deleteJson(route('mfa.devices.destroy', $mine))->assertOk();
        $this->assertDatabaseMissing('mfa_trusted_devices', ['id' => $mine]);
    }

    public function test_revoke_all_removes_trust(): void
    {
        [$user] = $this->enrolledVerified();
        app(TrustedDeviceService::class)->trust($user, Request::create('/'));
        app(TrustedDeviceService::class)->trust($user, Request::create('/'));

        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->postJson(route('mfa.devices.revoke-all'))->assertOk();

        $this->assertSame(0, MfaTrustedDevice::where('user_id', $user->id)->count());
    }

    public function test_there_is_no_way_to_turn_mfa_off(): void
    {
        $names = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn ($n) => str_starts_with($n, 'mfa.'));

        $this->assertFalse($names->contains(fn ($n) => str_contains($n, 'disable') || str_contains($n, 'off')));
        [$user] = $this->enrolledVerified();
        $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String()])
            ->deleteJson('/mfa/setup')->assertStatus(405);
    }
}
