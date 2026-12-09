<?php

namespace Tests\Feature\SignedPdf;

use App\Models\DigitalSignature;
use App\Models\IssuedPdf;
use App\Models\User;
use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class CaptureSignedPdfsTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'App\\Models\\VehicleRequest';
    private const PDF = "%PDF-1.7\n% a signed document\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->group(function () {
            Route::get('/_t/response', function () {
                SignedPdfRegistry::tag(self::TYPE, 5);

                return response(self::PDF, 200, ['Content-Type' => 'application/pdf']);
            });
            Route::get('/_t/stream', function () {
                SignedPdfRegistry::tag(self::TYPE, 5);

                return new StreamedResponse(function () { echo self::PDF; }, 200, ['Content-Type' => 'application/pdf']);
            });
            Route::get('/_t/untagged', fn () => response(self::PDF, 200, ['Content-Type' => 'application/pdf']));
            Route::get('/_t/html', function () {
                SignedPdfRegistry::tag(self::TYPE, 5);

                return response('<p>hi</p>');
            });
        });
    }

    private function sign(int $id = 5): void
    {
        $u = User::factory()->create();
        DigitalSignature::create([
            'signable_type' => self::TYPE, 'signable_id' => $id, 'signer_id' => $u->id, 'document_hash' => 'h', 'signature' => 's',
            'signature_type' => 'hmac', 'verification_token' => (string) Str::uuid(), 'document_title' => 'T', 'signed_at' => now(),
        ]);
    }

    public function test_a_tagged_pdf_response_of_a_signed_document_is_fingerprinted(): void
    {
        $this->sign();
        $this->get('/_t/response')->assertOk();

        $row = IssuedPdf::firstOrFail();
        $this->assertSame(hash('sha256', self::PDF), $row->sha256);
        $this->assertSame([self::TYPE, 5], [$row->signable_type, (int) $row->signable_id]);
    }

    public function test_a_streamed_pdf_is_fingerprinted_and_still_delivered_intact(): void
    {
        $this->sign();
        $response = $this->get('/_t/stream');

        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertSame(1, IssuedPdf::where('sha256', hash('sha256', self::PDF))->count());
    }

    public function test_an_untagged_pdf_a_non_pdf_and_an_unsigned_document_leave_the_registry_alone(): void
    {
        $this->sign();
        $this->get('/_t/untagged')->assertOk();
        $this->get('/_t/html')->assertOk();
        $this->assertSame(0, IssuedPdf::count());

        IssuedPdf::query()->delete();
        DigitalSignature::query()->delete(); // tagged, but the document has no signature
        $this->get('/_t/response')->assertOk();
        $this->assertSame(0, IssuedPdf::count());
    }
}
