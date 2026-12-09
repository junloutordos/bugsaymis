<?php

namespace Tests\Feature\SignedPdf;

use App\Http\Controllers\PdfCheckController;
use App\Models\DigitalSignature;
use App\Models\ITJobRequest;
use App\Models\IssuedPdf;
use App\Models\User;
use App\Services\ITJobRequestPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ERR report: deleting a word from a signed ITJR PDF still showed "authentic" on the QR page. */
class ItjrSignedPdfTest extends TestCase
{
    use RefreshDatabase;

    private function signedItjr(): ITJobRequest
    {
        $u = User::factory()->create();
        $itjr = ITJobRequest::create([
            'itjr_no' => '20261209-0001', 'user_id' => $u->id, 'category' => 'Hardware', 'title' => 'Keyboard',
            'description' => 'The keyboard does not work', 'status' => 'For Approval of DC', 'divisionchief_id' => $u->id, 'assignedto' => null,
        ]);
        DigitalSignature::create([
            'signable_type' => ITJobRequest::class, 'signable_id' => $itjr->id, 'signer_id' => $u->id, 'document_hash' => 'h', 'signature' => 's',
            'signature_type' => 'hmac', 'verification_token' => (string) Str::uuid(), 'document_title' => 'T',
            'metadata' => ['stage' => 'submission'], 'signed_at' => now(),
        ]);

        return $itjr;
    }

    private function bytesOf(ITJobRequest $itjr): string
    {
        // The PDF service lowers memory_limit to 256M; in a very long test process that is already exceeded and PHP throws.
        // That is a limit of the service, not of the registry, so run these tests on their own (tests/Feature/SignedPdf).
        $level = ob_get_level();
        ob_start();
        try {
            app(ITJobRequestPdfService::class)->stream($itjr)->sendContent();

            return ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function test_a_downloaded_signed_pdf_is_registered_and_an_edited_copy_is_not_official(): void
    {
        $itjr = $this->signedItjr();
        $bytes = $this->bytesOf($itjr);
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertSame(1, IssuedPdf::where('signable_type', ITJobRequest::class)->where('signable_id', $itjr->id)->count());

        $ref = PdfCheckController::refFor(ITJobRequest::class, $itjr->id);
        $this->postJson(route('verify.pdf-check'), ['ref' => $ref, 'pdf_base64' => base64_encode($bytes)])->assertJsonPath('state', 'official');

        // "Delete one word": any byte change must be caught.
        $edited = substr_replace($bytes, 'X', (int) (strlen($bytes) / 2), 1);
        $this->postJson(route('verify.pdf-check'), ['ref' => $ref, 'pdf_base64' => base64_encode($edited)])->assertJsonPath('state', 'not_official');
    }

    public function test_an_unsigned_itjr_pdf_is_not_registered(): void
    {
        $itjr = $this->signedItjr();
        DigitalSignature::query()->delete();
        $this->bytesOf($itjr);

        $this->assertSame(0, IssuedPdf::count());
    }

    public function test_the_verify_page_offers_the_file_check_and_no_longer_claims_tamper_proofing(): void
    {
        $itjr = $this->signedItjr();

        $this->get(route('itjr.verify', $itjr->itjr_no))->assertOk()
            ->assertSee('Check a PDF file')
            ->assertDontSee('has not been altered')
            ->assertDontSee('Tampering with the document will invalidate');
    }
}
