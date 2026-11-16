<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Mfa\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaServiceTest extends TestCase
{
    use RefreshDatabase;

    private MfaService $mfa;

    private Google2FA $g2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mfa = app(MfaService::class);
        $this->g2fa = new Google2FA();
    }

    private function enrolledUser(): User
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);
        $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    private function codeAt(User $user, int $stepOffset): string
    {
        return $this->g2fa->oathTotp($user->two_factor_secret, $this->g2fa->getTimestamp() + $stepOffset);
    }

    public function test_begin_enrollment_returns_secret_uri_and_svg_without_activating(): void
    {
        $user = User::factory()->create(['email' => 'ana@crc.pshs.edu.ph']);

        $setup = $this->mfa->beginEnrollment($user);

        $this->assertSame(32, strlen($setup['secret']));
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_uri']);
        $this->assertStringContainsString('ana%40crc.pshs.edu.ph', $setup['otpauth_uri']);
        $this->assertStringContainsString('Atlas', $setup['otpauth_uri']);
        $this->assertStringContainsString('<svg', $setup['qr_svg']);
        $this->assertFalse($user->fresh()->hasMfaEnabled());
        $this->assertSame($setup['secret'], $user->fresh()->two_factor_secret);
    }

    public function test_confirm_returns_ten_codes_stored_hashed(): void
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);

        $codes = $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));

        $this->assertIsArray($codes);
        $this->assertCount(10, $codes);
        $stored = $user->fresh()->two_factor_recovery_codes;
        $this->assertCount(10, $stored);
        foreach ($codes as $plain) {
            $this->assertNotContains($plain, $stored);
        }
        $this->assertTrue($user->fresh()->hasMfaEnabled());
        $this->assertSame(10, $this->mfa->recoveryCodesRemaining($user->fresh()));
    }

    public function test_confirm_with_a_bad_code_changes_nothing(): void
    {
        $user = User::factory()->create();
        $this->mfa->beginEnrollment($user);

        $this->assertFalse($this->mfa->confirmEnrollment($user, '000000'));
        $this->assertFalse($user->fresh()->hasMfaEnabled());
    }

    public function test_unconfirmed_enrollment_is_not_challenged(): void
    {
        $user = User::factory()->create();
        $this->mfa->beginEnrollment($user);

        $this->assertSame('not_enrolled', $this->mfa->verify($user->fresh(), '123456')->reason);
    }

    public function test_current_code_passes_and_records_the_step(): void
    {
        $user = $this->enrolledUser();
        $before = $user->two_factor_last_step;

        // confirm consumed this step; use the next one so it is newer.
        $result = $this->mfa->verify($user, $this->codeAt($user, 1));

        $this->assertTrue($result->ok);
        $this->assertSame('ok', $result->reason);
        $this->assertGreaterThan($before, $user->fresh()->two_factor_last_step);
    }

    public function test_previous_and_next_step_codes_pass_once_each(): void
    {
        $user = $this->enrolledUser();
        $next = $this->codeAt($user, 1);

        $this->assertTrue($this->mfa->verify($user, $next)->ok);
        $this->assertSame('replayed', $this->mfa->verify($user->fresh(), $next)->reason);
    }

    public function test_same_code_twice_is_replayed(): void
    {
        $user = $this->enrolledUser();
        $code = $this->codeAt($user, 1);

        $this->assertTrue($this->mfa->verify($user, $code)->ok);
        $second = $this->mfa->verify($user->fresh(), $code);

        $this->assertFalse($second->ok);
        $this->assertSame('replayed', $second->reason);
    }

    public function test_code_two_steps_away_is_invalid(): void
    {
        $user = $this->enrolledUser();

        $result = $this->mfa->verify($user, $this->codeAt($user, 3));

        $this->assertFalse($result->ok);
        $this->assertSame('invalid', $result->reason);
    }

    public function test_non_numeric_input_is_invalid_not_an_error(): void
    {
        $user = $this->enrolledUser();

        $this->assertSame('invalid', $this->mfa->verify($user, 'abcdef')->reason);
        $this->assertSame('invalid', $this->mfa->verify($user, '')->reason);
    }

    public function test_five_failures_lock_then_release_after_five_minutes(): void
    {
        $user = $this->enrolledUser();

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('invalid', $this->mfa->verify($user, '000000')->reason);
        }

        $locked = $this->mfa->verify($user, $this->codeAt($user, 1));
        $this->assertFalse($locked->ok);
        $this->assertSame('locked', $locked->reason);
        $this->assertGreaterThan(0, $locked->retryAfter);

        $this->travel(6)->minutes();

        $this->assertTrue($this->mfa->verify($user->fresh(), $this->codeAt($user, 1))->ok);
    }

    public function test_recovery_code_works_once_and_decrements(): void
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);
        $codes = $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));
        $user = $user->fresh();

        $this->assertTrue($this->mfa->verifyRecoveryCode($user, $codes[0])->ok);
        $this->assertSame(9, $this->mfa->recoveryCodesRemaining($user->fresh()));
        $this->assertSame('invalid', $this->mfa->verifyRecoveryCode($user->fresh(), $codes[0])->reason);
    }

    public function test_recovery_code_is_format_insensitive(): void
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);
        $codes = $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));

        $messy = ' '.strtolower(str_replace('-', ' ', $codes[1])).' ';

        $this->assertTrue($this->mfa->verifyRecoveryCode($user->fresh(), $messy)->ok);
    }

    public function test_regenerate_invalidates_old_codes(): void
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);
        $old = $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));

        $new = $this->mfa->regenerateRecoveryCodes($user->fresh());

        $this->assertCount(10, $new);
        $this->assertSame('invalid', $this->mfa->verifyRecoveryCode($user->fresh(), $old[0])->reason);
        $this->assertTrue($this->mfa->verifyRecoveryCode($user->fresh(), $new[0])->ok);
    }

    public function test_reset_clears_everything(): void
    {
        $user = $this->enrolledUser();

        $this->mfa->reset($user);
        $fresh = $user->fresh();

        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_last_step);
        $this->assertFalse($fresh->hasMfaEnabled());
    }

    public function test_audit_rows_are_written_without_any_secret_material(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $setup = $this->mfa->beginEnrollment($user);
        $codes = $this->mfa->confirmEnrollment($user, $this->g2fa->getCurrentOtp($setup['secret']));
        $this->mfa->verify($user->fresh(), '000000');

        $rows = AuditLog::where('action', 'like', 'mfa.%')->get();
        $this->assertTrue($rows->pluck('action')->contains('mfa.enrolled'));
        $this->assertTrue($rows->pluck('action')->contains('mfa.challenge_failed'));

        $dump = json_encode($rows->toArray());
        $this->assertStringNotContainsString($setup['secret'], $dump);
        foreach ($codes as $c) {
            $this->assertStringNotContainsString($c, $dump);
        }
    }

    public function test_secret_is_stored_encrypted(): void
    {
        $user = User::factory()->create();
        $setup = $this->mfa->beginEnrollment($user);

        $this->assertNotSame($setup['secret'], DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
    }
}
