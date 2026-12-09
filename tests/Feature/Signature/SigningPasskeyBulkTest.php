<?php

namespace Tests\Feature\Signature;

use App\Models\ClassRecord\IlaComplianceSummary;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\Support\VirtualAuthenticator;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** One passkey tap covers a whole bulk approve (the Inbox re-checks the signer once per item inside one request). */
class SigningPasskeyBulkTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    public function test_one_tap_approves_every_selected_item_in_a_bulk_request(): void
    {
        config(['mfa.passkeys.enabled' => true, 'mfa.passkeys.rp_id' => 'mis.crc.pshs.edu.ph', 'mfa.passkeys.origins' => ['https://mis.crc.pshs.edu.ph']]);
        $this->setUpWorld();
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/test.png', 'png');
        $cid->forceFill(['signature_pin' => '123456', 'electronic_signature' => 'signatures/test.png'])->save();
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($cid);
        $mfa->confirmEnrollment($cid, (new Google2FA())->getCurrentOtp($setup['secret']));
        $cid = $cid->fresh();
        $auth = new VirtualAuthenticator('mis.crc.pshs.edu.ph', 'https://mis.crc.pshs.edu.ph');
        $passkeys = app(PasskeyService::class);
        $passkeys->register($cid, $auth->createCredential($passkeys->registrationOptions($cid)), 'Laptop');
        $cid->forceFill(['signature_passkey_enabled' => true])->save();

        $ids = [];
        foreach ([911, 912, 913] as $section) {
            $ids[] = IlaComplianceSummary::create([
                'school_year_id' => $this->sy->id, 'section_id' => $section, 'quarter' => 1, 'status' => IlaComplianceSummary::STATUS_AWAITING_CID, 'cycle' => 1,
                'snapshot' => ['rows' => []], 'prepared_by_id' => $acidaa->id, 'prepared_at' => now(),
            ])->id;
        }

        $this->actingAs($cid)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
        $options = $this->postJson(route('profile.signature.passkey.options'))->assertOk()->json();
        $this->postJson(route('profile.signature.passkey.verify'), ['credential' => $auth->getAssertion($options)])->assertOk();

        $res = $this->postJson('/inbox/bulk-approve', ['type' => 'ila_compliance_summaries', 'ids' => $ids, 'pin' => 'passkey'])->assertOk();

        $this->assertEqualsCanonicalizing($ids, $res->json('approved'));
        $this->assertSame([], $res->json('skipped'));

        // the grant was spent by that one request: a second bulk with the same sentinel is refused
        $this->postJson('/inbox/bulk-approve', ['type' => 'ila_compliance_summaries', 'ids' => $ids, 'pin' => 'passkey'])->assertStatus(422)->assertJsonValidationErrors('pin');
    }
}
