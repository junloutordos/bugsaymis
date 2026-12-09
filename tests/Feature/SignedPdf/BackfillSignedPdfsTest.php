<?php

namespace Tests\Feature\SignedPdf;

use App\Models\DigitalSignature;
use App\Models\Issuance;
use App\Models\IssuedPdf;
use App\Models\User;
use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackfillSignedPdfsTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.7\n% released memo\n%%EOF";

    private function issuance(string $control, bool $signed): Issuance
    {
        $creator = User::factory()->create();
        $issuance = Issuance::create([
            'type' => 'MEMO', 'control_number' => $control, 'series_no' => 1, 'year' => 2026, 'month' => 8, 'title' => 'Memo',
            'recipient_type' => 'individual_staff', 'status' => 'released', 'released_at' => now(), 'created_by' => $creator->id,
        ]);
        if ($signed) {
            DigitalSignature::create([
                'signable_type' => Issuance::class, 'signable_id' => $issuance->id, 'signer_id' => $creator->id, 'document_hash' => 'h',
                'signature' => 's', 'signature_type' => 'hmac', 'verification_token' => (string) Str::uuid(), 'document_title' => 'Memo',
                'signed_at' => now(),
            ]);
        }

        return $issuance;
    }

    public function test_a_dry_run_changes_nothing_and_apply_records_the_stored_file_of_a_signed_document(): void
    {
        Storage::fake('s3');
        $issuance = $this->issuance('MEMO-2026-08-0001', true);
        Storage::disk('s3')->put('issuances/MEMO-2026-08-0001.pdf', self::PDF);

        $this->artisan('pdf:backfill')->assertSuccessful();
        $this->assertSame(0, IssuedPdf::count(), 'dry run must not write');

        $this->artisan('pdf:backfill', ['--apply' => true])->assertSuccessful();

        $row = IssuedPdf::firstOrFail();
        $this->assertSame(hash('sha256', self::PDF), $row->sha256);
        $this->assertSame([Issuance::class, $issuance->id], [$row->signable_type, (int) $row->signable_id]);
        $this->assertSame('official', app(SignedPdfRegistry::class)->check(self::PDF, Issuance::class, $issuance->id)['state']);
    }

    public function test_the_recorded_date_is_when_the_file_was_stored_not_when_the_command_ran(): void
    {
        Storage::fake('s3');
        $this->issuance('MEMO-2026-08-0002', true);
        Storage::disk('s3')->put('issuances/MEMO-2026-08-0002.pdf', self::PDF);
        $stored = now()->subDays(30)->startOfSecond();
        touch(Storage::disk('s3')->path('issuances/MEMO-2026-08-0002.pdf'), $stored->timestamp);

        $this->artisan('pdf:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame($stored->timestamp, IssuedPdf::firstOrFail()->issued_at->timestamp);
    }

    public function test_it_is_safe_to_run_twice_and_skips_unsigned_documents_and_missing_files(): void
    {
        Storage::fake('s3');
        $this->issuance('MEMO-2026-08-0003', true);
        $this->issuance('MEMO-2026-08-0004', false); // no signature
        $this->issuance('MEMO-2026-08-0005', true);  // signed, but no stored file
        Storage::disk('s3')->put('issuances/MEMO-2026-08-0003.pdf', self::PDF);
        Storage::disk('s3')->put('issuances/MEMO-2026-08-0004.pdf', self::PDF);

        $this->artisan('pdf:backfill', ['--apply' => true])->assertSuccessful();
        $this->artisan('pdf:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame(1, IssuedPdf::count());
    }

    public function test_a_file_that_is_not_a_pdf_is_never_recorded(): void
    {
        Storage::fake('s3');
        $this->issuance('MEMO-2026-08-0006', true);
        Storage::disk('s3')->put('issuances/MEMO-2026-08-0006.pdf', 'oops, an error page');

        $this->artisan('pdf:backfill', ['--apply' => true])->assertSuccessful();

        $this->assertSame(0, IssuedPdf::count());
    }
}
