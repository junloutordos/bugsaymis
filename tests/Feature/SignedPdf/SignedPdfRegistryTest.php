<?php

namespace Tests\Feature\SignedPdf;

use App\Http\Controllers\PdfCheckController;
use App\Models\DigitalSignature;
use App\Models\IssuedPdf;
use App\Models\User;
use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignedPdfRegistryTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'App\\Models\\ITJobRequest';

    private function pdf(string $text = 'Hello world this is the request'): string
    {
        return "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% {$text}\n%%EOF";
    }

    private function sign(int $id): void
    {
        $u = User::factory()->create();
        DigitalSignature::create([
            'signable_type' => self::TYPE, 'signable_id' => $id, 'signer_id' => $u->id, 'document_hash' => 'h', 'signature' => 's',
            'signature_type' => 'hmac', 'verification_token' => (string) \Illuminate\Support\Str::uuid(), 'document_title' => 'T', 'signed_at' => now(),
        ]);
    }

    public function test_an_issued_file_is_stored_as_a_sealed_hash_only_and_is_idempotent(): void
    {
        $reg = app(SignedPdfRegistry::class);
        $row = $reg->register($this->pdf(), self::TYPE, 7);

        $this->assertSame(hash('sha256', $this->pdf()), $row->sha256);
        $this->assertSame(strlen($this->pdf()), $row->size_bytes);
        $this->assertContains($row->seal_type, ['kms', 'hmac']);
        $reg->register($this->pdf(), self::TYPE, 7);
        $this->assertSame(1, IssuedPdf::count());
    }

    public function test_the_exact_file_is_official_and_a_deleted_word_is_not(): void
    {
        $reg = app(SignedPdfRegistry::class);
        $reg->register($this->pdf('Hello world this is the request'), self::TYPE, 7);

        $this->assertSame('official', $reg->check($this->pdf('Hello world this is the request'), self::TYPE, 7)['state']);
        $this->assertSame('not_official', $reg->check($this->pdf('Hello world is the request'), self::TYPE, 7)['state']);
    }

    public function test_a_file_that_is_not_a_pdf_is_unreadable(): void
    {
        $this->assertSame('unreadable', app(SignedPdfRegistry::class)->check('not a pdf at all', self::TYPE, 7)['state']);
    }

    public function test_a_file_issued_for_another_document_is_called_out(): void
    {
        $reg = app(SignedPdfRegistry::class);
        $reg->register($this->pdf(), self::TYPE, 8);

        $this->assertSame('official_other_document', $reg->check($this->pdf(), self::TYPE, 7)['state']);
    }

    public function test_a_hash_inserted_by_hand_without_a_valid_seal_does_not_count(): void
    {
        IssuedPdf::create([
            'sha256' => hash('sha256', $this->pdf()), 'signable_type' => self::TYPE, 'signable_id' => 7, 'signature_count' => 0,
            'size_bytes' => 10, 'issued_at' => now(), 'seal_type' => 'hmac', 'seal' => 'forged',
        ]);

        $this->assertSame('not_official', app(SignedPdfRegistry::class)->check($this->pdf(), self::TYPE, 7)['state']);
    }

    public function test_a_document_with_no_recorded_copy_is_told_apart_from_one_whose_copies_do_not_match(): void
    {
        $reg = app(SignedPdfRegistry::class);

        // Nothing was ever recorded for document 7 (it was issued before the registry existed).
        $first = $reg->check($this->pdf('anything'), self::TYPE, 7);
        $this->assertSame('not_official', $first['state']);
        $this->assertFalse($first['document_has_records']);

        // Once a copy is on record, a different file for the same document is a plain mismatch.
        $reg->register($this->pdf(), self::TYPE, 7);
        $second = $reg->check($this->pdf('edited'), self::TYPE, 7);
        $this->assertSame('not_official', $second['state']);
        $this->assertTrue($second['document_has_records']);
    }

    public function test_a_file_issued_before_the_latest_signature_is_flagged_as_older(): void
    {
        $reg = app(SignedPdfRegistry::class);
        $this->sign(7);
        $reg->register($this->pdf(), self::TYPE, 7);
        $this->assertFalse($reg->check($this->pdf(), self::TYPE, 7)['older_than_latest_signature']);

        $this->sign(7);
        $this->assertTrue($reg->check($this->pdf(), self::TYPE, 7)['older_than_latest_signature']);
    }

    public function test_the_public_endpoint_needs_no_login_and_answers_with_the_state(): void
    {
        app(SignedPdfRegistry::class)->register($this->pdf(), self::TYPE, 7);
        $ref = PdfCheckController::refFor(self::TYPE, 7);

        $this->postJson(route('verify.pdf-check'), ['ref' => $ref, 'pdf_base64' => 'data:application/pdf;base64,' . base64_encode($this->pdf())])
            ->assertOk()->assertJsonPath('state', 'official')->assertJsonStructure(['issued_at']);
        $this->postJson(route('verify.pdf-check'), ['ref' => $ref, 'pdf_base64' => base64_encode($this->pdf('edited'))])
            ->assertOk()->assertJsonPath('state', 'not_official');
    }

    public function test_a_bad_reference_or_an_oversized_file_is_refused(): void
    {
        $this->postJson(route('verify.pdf-check'), ['ref' => 'garbage', 'pdf_base64' => base64_encode($this->pdf())])->assertStatus(422);

        $ref = PdfCheckController::refFor(self::TYPE, 7);
        $this->postJson(route('verify.pdf-check'), ['ref' => $ref, 'pdf_base64' => str_repeat('A', 21 * 1024 * 1024)])->assertStatus(422);
    }
}
