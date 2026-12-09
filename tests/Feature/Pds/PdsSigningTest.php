<?php

namespace Tests\Feature\Pds;

use App\Models\DigitalSignature;
use App\Models\Pds;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Pds\PdsSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdsSigningTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private function owner(bool $withPin = true): User
    {
        $u = User::factory()->create(['name' => 'Juan Dela Cruz']);
        if ($withPin) {
            app(DigitalSignatureService::class)->setPin($u, '123456');
        }

        return $u;
    }

    private function pds(User $u): Pds
    {
        $pds = Pds::create(['user_id' => $u->id]);
        $pds->personalInfo()->create(['surname' => 'Dela Cruz', 'first_name' => 'Juan', 'date_of_birth' => '1990-02-01', 'tin_no' => '123-456-789-000']);

        return $pds;
    }

    private function sign(User $u, Pds $pds, ?string $pin = '123456')
    {
        return $this->actingAs($u)->postJson(route('pds.sign', $pds), ['pin' => $pin]);
    }

    public function test_owner_signs_with_pin_and_status_becomes_valid(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->assertSame('unsigned', app(PdsSigningService::class)->status($pds)['state']);

        $this->sign($u, $pds)->assertOk();

        $this->assertSame('valid', app(PdsSigningService::class)->status($pds)['state']);
        $this->assertDatabaseHas('digital_signatures', ['signable_type' => Pds::class, 'signable_id' => $pds->id, 'signer_id' => $u->id]);
    }

    public function test_wrong_pin_is_rejected_and_nothing_is_signed(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds, '000000')->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_signing_requires_a_signature_pin_to_exist(): void
    {
        $u = $this->owner(false);
        $pds = $this->pds($u);
        $this->sign($u, $pds, null)->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_only_the_owner_can_sign(): void
    {
        $owner = $this->owner();
        $pds = $this->pds($owner);
        $other = $this->owner();
        $this->sign($other, $pds)->assertForbidden();
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_locked_signing_blocks_the_signature(): void
    {
        $u = $this->owner();
        $u->forceFill(['signature_locked_at' => now()])->save();
        $this->sign($u, $this->pds($u))->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_editing_after_signing_marks_the_signature_changed_and_blanks_the_print_signature(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds)->assertOk();
        $svc = app(PdsSigningService::class);
        $this->assertNotNull($svc->signaturePayload($pds));

        $pds->personalInfo()->update(['first_name' => 'Johnny']);

        $this->assertSame('changed', $svc->status($pds)['state']);
        $this->assertNull($svc->signaturePayload($pds));
        $html = $this->actingAs($u)->get(route('pds.print.html', $pds))->getContent();
        $this->assertStringNotContainsString('data:image/png;base64', $html);
    }

    public function test_resigning_after_a_change_makes_it_valid_again(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds)->assertOk();
        $pds->personalInfo()->update(['first_name' => 'Johnny']);
        $this->sign($u, $pds)->assertOk();
        $this->assertSame('valid', app(PdsSigningService::class)->status($pds)['state']);
    }

    public function test_signed_print_carries_the_signed_date_and_a_qr_on_every_page(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds)->assertOk();
        $html = $this->actingAs($u)->get(route('pds.print.html', $pds))->getContent();
        $this->assertStringContainsString(now('Asia/Manila')->format('d/m/Y'), $html);
        $this->assertSame(4, substr_count($html, 'data:image/png;base64'), 'one QR per page (no signature image drawn, none saved)');
    }

    public function test_verification_page_vouches_for_the_signer_without_exposing_pds_content(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds)->assertOk();
        $token = DigitalSignature::first()->verification_token;

        $res = $this->get(route('document.verify', $token))->assertOk();
        $res->assertInertia(fn ($p) => $p->component('Verify/Show')->where('valid', true)->where('record.signer.name', 'Juan Dela Cruz')
            ->where('record.signer.badge_id', null)->where('signerSignatureUri', null));
        $this->assertStringNotContainsString('123-456-789-000', $res->getContent());
    }

    public function test_verification_page_flags_a_pds_edited_after_signing(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->sign($u, $pds)->assertOk();
        $token = DigitalSignature::first()->verification_token;
        $pds->personalInfo()->update(['first_name' => 'Johnny']);

        $this->get(route('document.verify', $token))->assertOk()
            ->assertInertia(fn ($p) => $p->where('signatures.0.valid', false)->where('record.metadata.Status', 'Edited after signing — this signature no longer matches the current document'));
    }

    public function test_edit_page_exposes_the_signature_state_and_pin_flag_to_the_owner(): void
    {
        $u = $this->owner();
        $pds = $this->pds($u);
        $this->actingAs($u)->get(route('pds.edit', $pds))->assertInertia(fn ($p) => $p->where('signature.state', 'unsigned')->where('hasPin', true));

        $this->sign($u, $pds)->assertOk();
        $this->actingAs($u)->get(route('pds.edit', $pds))->assertInertia(fn ($p) => $p->where('signature.state', 'valid')->has('signature.verify_url'));
    }
}
