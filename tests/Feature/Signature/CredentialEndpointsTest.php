<?php

namespace Tests\Feature\Signature;

use App\Mail\SignatureCredentialChangedMail;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class CredentialEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function withPin(User $u, string $pin = '123456'): User
    {
        app(DigitalSignatureService::class)->setPin($u, $pin);

        return $u->fresh();
    }

    private function proofed(User $u)
    {
        return $this->actingAs($u)->withSession(['sigcred_proof_at' => now()->toIso8601String()]);
    }

    private function pinBody(array $extra = []): array
    {
        return array_merge(['pin' => '654321', 'pin_confirmation' => '654321'], $extra);
    }

    public function test_first_pin_without_proof_is_409_for_email_users(): void
    {
        $u = $this->user();

        $this->actingAs($u)->postJson(route('profile.signature.pin'), $this->pinBody())
            ->assertStatus(409)->assertJsonPath('proof_required', 'email');

        $this->assertNull($u->fresh()->signature_pin);
    }

    public function test_mfa_user_without_a_fresh_step_up_gets_428(): void
    {
        $u = $this->user(['two_factor_confirmed_at' => now()]);

        $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->subHour()->toIso8601String()])
            ->postJson(route('profile.signature.pin'), $this->pinBody())
            ->assertStatus(428)->assertJsonPath('mfa_step_up', true);
    }

    public function test_first_pin_with_proof_is_set_audited_notified_and_emailed_without_the_pin(): void
    {
        $u = $this->user();

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody())->assertOk();

        $this->assertNotNull($u->fresh()->signature_pin);
        $this->assertNotNull($u->fresh()->signature_credentials_changed_at);
        $this->assertTrue(AuditLog::where('action', 'signature.pin_set')->where('auditable_id', $u->id)->exists());
        $this->assertSame(1, $u->notifications()->count());
        Mail::assertSent(SignatureCredentialChangedMail::class, function ($m) use ($u) {
            $html = $m->render();

            return $m->hasTo($u->email) && str_contains($html, '/signature/lock/') && ! str_contains($html, '654321');
        });
        $this->assertFalse(AuditLog::where('new_values', 'like', '%654321%')->exists());
    }

    public function test_changing_the_pin_needs_the_current_pin(): void
    {
        $u = $this->withPin($this->user());

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody())->assertStatus(422)->assertJsonValidationErrors('current_pin');
        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody(['current_pin' => '000000']))->assertStatus(422)->assertJsonValidationErrors('current_pin');

        $this->assertTrue(\Hash::check('123456', $u->fresh()->signature_pin));
    }

    public function test_changing_the_pin_with_the_current_pin_works_and_is_recorded_as_changed(): void
    {
        $u = $this->withPin($this->user());

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody(['current_pin' => '123456']))->assertOk();

        $this->assertTrue(\Hash::check('654321', $u->fresh()->signature_pin));
        $this->assertTrue(AuditLog::where('action', 'signature.pin_changed')->exists());
    }

    public function test_forgot_pin_needs_only_the_proof(): void
    {
        $u = $this->withPin($this->user());

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody(['forgot' => true]))->assertOk();

        $this->assertTrue(\Hash::check('654321', $u->fresh()->signature_pin));
    }

    public function test_replacing_the_image_needs_proof_and_the_current_pin_and_keeps_the_old_object(): void
    {
        $u = $this->withPin($this->user());
        Storage::disk('s3')->put('signatures/old.png', 'old');
        $u->forceFill(['electronic_signature' => 'signatures/old.png'])->save();

        $this->actingAs($u)->postJson(route('profile.signature.save'), ['signature_base64' => self::PNG, 'current_pin' => '123456'])->assertStatus(409);
        $this->proofed($u)->postJson(route('profile.signature.save'), ['signature_base64' => self::PNG])->assertStatus(422)->assertJsonValidationErrors('current_pin');

        $this->proofed($u)->postJson(route('profile.signature.save'), ['signature_base64' => self::PNG, 'current_pin' => '123456'])->assertOk();

        Storage::disk('s3')->assertExists('signatures/old.png'); // never deleted
        $this->assertNotSame('signatures/old.png', $u->fresh()->electronic_signature);
        $this->assertTrue(AuditLog::where('action', 'signature.image_replaced')->exists());
    }

    public function test_bad_images_are_rejected(): void
    {
        $u = $this->user();

        foreach ([
            'data:image/png;base64,'.base64_encode('this is not an image'),
            'data:image/png;base64,'.base64_encode(str_repeat('A', 600 * 1024)),
            'data:image/jpeg;base64,'.base64_encode('x'),
        ] as $bad) {
            $this->proofed($u)->postJson(route('profile.signature.save'), ['signature_base64' => $bad])->assertStatus(422);
        }
        $this->assertNull($u->fresh()->electronic_signature);
    }

    public function test_removing_the_image_needs_proof_and_pin(): void
    {
        $u = $this->withPin($this->user());
        $u->forceFill(['electronic_signature' => 'signatures/x.png'])->save();

        $this->actingAs($u)->deleteJson(route('profile.signature.remove'), ['current_pin' => '123456'])->assertStatus(409);
        $this->proofed($u)->deleteJson(route('profile.signature.remove'), ['current_pin' => '000000'])->assertStatus(422);
        $this->proofed($u)->deleteJson(route('profile.signature.remove'), ['current_pin' => '123456'])->assertOk();

        $this->assertNull($u->fresh()->electronic_signature);
        $this->assertTrue(AuditLog::where('action', 'signature.image_removed')->exists());
    }

    public function test_a_locked_user_cannot_change_but_can_ask_for_a_code_and_unlock(): void
    {
        $u = $this->withPin($this->user());
        $u->forceFill(['signature_locked_at' => now()])->save();

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody(['current_pin' => '123456']))->assertStatus(423);

        $this->flushSession();
        $this->actingAs($u)->postJson(route('profile.signature.code'))->assertOk();
        $this->actingAs($u)->postJson(route('profile.signature.unlock'))->assertStatus(409);
        $this->proofed($u)->postJson(route('profile.signature.unlock'))->assertOk();

        $this->assertNull($u->fresh()->signature_locked_at);
        $this->assertTrue(AuditLog::where('action', 'signature.unlocked')->exists());
    }

    public function test_a_locked_user_cannot_sign_with_or_without_a_pin(): void
    {
        $svc = app(DigitalSignatureService::class);
        $withPin = $this->withPin($this->user());
        $withPin->forceFill(['signature_locked_at' => now()])->save();
        $noPin = $this->user(['signature_locked_at' => now()]);

        $this->assertFalse($svc->verifyPin($withPin->fresh(), '123456'));
        foreach ([$withPin->fresh(), $noPin->fresh()] as $u) {
            try {
                $svc->assertSigningPin($u, '123456');
                $this->fail('a locked user must not sign');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString('locked', $e->errors()['pin'][0]);
            }
        }
    }

    public function test_a_locked_user_cannot_create_a_signature_even_with_no_pin(): void
    {
        $noPin = $this->user(['signature_locked_at' => now()]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(DigitalSignatureService::class)->sign($noPin, \App\Models\User::class, $noPin->id, 'Doc', 'content');
    }

    public function test_lock_and_unlock_emails_carry_no_lock_link(): void
    {
        $u = $this->withPin($this->user());
        $svc = app(\App\Services\SignatureCredentialService::class);

        $svc->lock($u);
        $svc->unlock($u->fresh());

        Mail::assertSent(SignatureCredentialChangedMail::class, 2);
        Mail::assertSent(SignatureCredentialChangedMail::class, fn ($m) => $m->what === 'Signing unlocked' && $m->lockUrl === null && ! str_contains($m->render(), 'signature/lock'));
        Mail::assertSent(SignatureCredentialChangedMail::class, fn ($m) => $m->what === 'Signing locked' && $m->lockUrl === null);
    }

    public function test_the_wasnt_me_link_locks_signing_and_rejects_tampering(): void
    {
        $u = $this->withPin($this->user());
        $url = URL::temporarySignedRoute('signature.lock', now()->addDays(7), ['user' => $u->id]);

        $this->get($url.'x')->assertForbidden();
        $this->assertNull($u->fresh()->signature_locked_at);

        $this->get($url)->assertRedirect();
        $this->assertNotNull($u->fresh()->signature_locked_at);
        $this->get($url)->assertRedirect(); // idempotent
        $this->assertSame(1, AuditLog::where('action', 'signature.locked')->count());

        $expired = URL::temporarySignedRoute('signature.lock', now()->subMinute(), ['user' => $this->user()->id]);
        $this->get($expired)->assertForbidden();
    }

    public function test_admin_reset_clears_credentials_notifies_and_is_admin_only(): void
    {
        $target = $this->withPin($this->user());
        $target->forceFill(['electronic_signature' => 'signatures/t.png', 'signature_locked_at' => now()])->save();
        $admin = $this->user();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));
        $plain = $this->user();

        $this->actingAs($plain)->postJson(route('admin.signature.reset', $target->id))->assertForbidden();

        $this->actingAs($admin)->withSession(['mfa_fresh_at' => now()->toIso8601String()])->postJson(route('admin.signature.reset', $target->id))->assertOk();

        $t = $target->fresh();
        $this->assertNull($t->signature_pin);
        $this->assertNull($t->electronic_signature);
        $this->assertNull($t->signature_locked_at);
        $this->assertTrue(AuditLog::where('action', 'signature.admin_reset')->exists());
        Mail::assertSent(SignatureCredentialChangedMail::class, fn ($m) => $m->hasTo($target->email));
    }

    public function test_credential_endpoints_are_forbidden_while_an_admin_is_viewing_as_the_user(): void
    {
        $u = $this->user();
        $this->partialMock(ImpersonationService::class)->shouldReceive('rehearsalApplies')->andReturn(true);

        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody())->assertForbidden();
        $this->proofed($u)->postJson(route('profile.signature.save'), ['signature_base64' => self::PNG])->assertForbidden();
    }

    public function test_code_requests_are_throttled(): void
    {
        $u = $this->user();

        foreach (range(1, 6) as $i) {
            $this->actingAs($u)->postJson(route('profile.signature.code'));
        }

        $this->actingAs($u)->postJson(route('profile.signature.code'))->assertStatus(429);
    }

    public function test_the_page_exposes_security_state(): void
    {
        $u = $this->withPin($this->user());
        $this->proofed($u)->postJson(route('profile.signature.pin'), $this->pinBody(['current_pin' => '123456']));

        $this->actingAs($u)->get(route('profile.signature'))->assertInertia(fn ($p) => $p->where('proofKind', 'email')->where('locked', false)
            ->has('activity', 1)->where('activity.0.label', fn ($l) => is_string($l) && $l !== ''));
    }
}
