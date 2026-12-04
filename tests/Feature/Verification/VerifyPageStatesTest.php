<?php
namespace Tests\Feature\Verification;
use Tests\TestCase;
class VerifyPageStatesTest extends TestCase
{
    public function test_valid_states_render(): void
    {
        $d = \Carbon\Carbon::parse('2026-12-04 10:00');
        $sig = (object) ['signature_type' => 'kms', 'signed_at' => $d, 'document_hash' => str_repeat('a', 64), 'signer' => (object) ['name' => 'Maria Santos', 'position' => 'Director']];
        $coa = view('coa.verify', ['valid' => true, 'tampered' => false, 'reason' => null, 'sig' => $sig, 'documentUrl' => '/x', 'certificate' => (object) ['control_number' => 'COA-1', 'visitor_name' => 'Juan', 'organization' => 'DOST', 'visit' => (object) ['date_from' => $d, 'date_to' => $d, 'purpose' => 'Visit', 'issued_at' => $d]]])->render();
        $this->assertStringContainsString('Authentic &amp; Unmodified', $coa);
        $this->assertStringContainsString('COA-1', $coa);
        $item = new class { public $archived_at = null; public $display_number = 'MC-1'; public $title = 'T'; public $type_label = 'Memo'; public $document_kind = 'erratum'; public $document_kind_label = 'Erratum'; public $qr_token = 'tok'; public $content_hash = 'abc'; public $released_at = null; public $creator = null; public function isSupplement() { return false; } };
        foreach ([[false, null, 'Authentic'], [true, 'content', 'Content Changed'], [true, 'signature', 'Signature Invalid'], [false, 'no_signature', 'Not Digitally Signed']] as [$t, $r, $see]) {
            $html = view('issuances.verify', ['valid' => true, 'tampered' => $t, 'reason' => $r, 'issuance' => $item, 'sig' => $r === 'no_signature' ? null : $sig, 'sigUri' => null, 'documentUrl' => '/x', 'parentIssuance' => null, 'supplements' => collect([$item])])->render();
            $this->assertStringContainsString($see, $html);
            $this->assertStringContainsString('MC-1', $html);
        }
    }
}
