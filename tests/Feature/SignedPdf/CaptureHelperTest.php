<?php

namespace Tests\Feature\SignedPdf;

use App\Models\DigitalSignature;
use App\Models\IssuedPdf;
use App\Models\User;
use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** PDFs built in queued jobs (emailed or stored, never sent as an HTTP response) are fingerprinted through capture(). */
class CaptureHelperTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'App\\Models\\TeacherEvaluation\\Period';
    private const PDF = "%PDF-1.7\n% results packet\n%%EOF";

    private function sign(int $id): void
    {
        $u = User::factory()->create();
        DigitalSignature::create([
            'signable_type' => self::TYPE, 'signable_id' => $id, 'signer_id' => $u->id, 'document_hash' => 'h', 'signature' => 's',
            'signature_type' => 'hmac', 'verification_token' => (string) Str::uuid(), 'document_title' => 'T', 'signed_at' => now(),
        ]);
    }

    public function test_capture_registers_the_file_for_the_document_the_builder_tagged(): void
    {
        $this->sign(3);

        $bytes = SignedPdfRegistry::capture(function () {
            SignedPdfRegistry::tag(self::TYPE, 3);

            return self::PDF;
        });

        $this->assertSame(self::PDF, $bytes);
        $this->assertSame(1, IssuedPdf::where('signable_type', self::TYPE)->where('signable_id', 3)->count());
    }

    public function test_tags_from_an_earlier_job_in_the_same_worker_do_not_leak_into_the_next_file(): void
    {
        $this->sign(3);
        $this->sign(4);

        SignedPdfRegistry::capture(function () {
            SignedPdfRegistry::tag(self::TYPE, 3);

            return self::PDF;
        });
        SignedPdfRegistry::capture(function () {
            SignedPdfRegistry::tag(self::TYPE, 4);

            return "%PDF-1.7\n% another\n%%EOF";
        });

        $this->assertSame(0, IssuedPdf::where('signable_id', 3)->where('sha256', hash('sha256', "%PDF-1.7\n% another\n%%EOF"))->count());
        $this->assertSame(2, IssuedPdf::count());
    }

    public function test_a_builder_that_tags_nothing_registers_nothing(): void
    {
        $this->assertSame(self::PDF, SignedPdfRegistry::capture(fn () => self::PDF));
        $this->assertSame(0, IssuedPdf::count());
    }
}
