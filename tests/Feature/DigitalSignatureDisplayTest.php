<?php

namespace Tests\Feature;

use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The uniform digital-signature presentation: block, stamp and verification footer. */
class DigitalSignatureDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_at_uses_one_philippine_time_format(): void
    {
        // 01:30 UTC = 9:30 AM in Manila
        $this->assertSame('Oct 13, 2026 · 9:30 AM', DigitalSignatureService::formatSignedAt(Carbon::parse('2026-10-13 01:30:00', 'UTC')));
        $this->assertSame('Oct 13, 2026 · 9:30 AM', DigitalSignatureService::formatSignedAt('2026-10-13T01:30:00Z'));
        $this->assertNull(DigitalSignatureService::formatSignedAt(null));
    }

    public function test_block_shows_label_name_and_date_in_two_columns(): void
    {
        $html = view('partials.signature.block', [
            'image' => 'data:image/png;base64,AAAA', 'name' => 'Juan Dela Cruz',
            'position' => 'Campus Director', 'signedAt' => Carbon::parse('2026-10-13 09:30:00', 'Asia/Manila'),
        ])->render();

        $this->assertStringContainsString('src="data:image/png;base64,AAAA"', $html);
        $this->assertStringContainsString('Digitally signed by', $html);
        $this->assertStringContainsString('Juan Dela Cruz', $html);
        $this->assertStringContainsString('Oct 13, 2026 · 9:30 AM', $html);
        $this->assertSame(2, substr_count($html, '<td'));
    }

    public function test_block_drops_the_image_column_when_there_is_no_image_and_labels_historical(): void
    {
        $html = view('partials.signature.block', [
            'name' => 'Maria Santos', 'signedAt' => '2026-10-13T01:30:00Z', 'historical' => true,
        ])->render();

        $this->assertSame(1, substr_count($html, '<td'));
        $this->assertStringContainsString('Recorded signature by', $html);
        $this->assertStringNotContainsString('Digitally signed by', $html);
    }

    public function test_stamp_renders_label_and_date(): void
    {
        $html = view('partials.signature.stamp', ['signedAt' => '2026-10-13T01:30:00Z'])->render();

        $this->assertStringContainsString('Digitally signed', $html);
        $this->assertStringContainsString('Oct 13, 2026 · 9:30 AM', $html);
    }

    public function test_document_footer_is_null_without_signatures_and_counts_them_otherwise(): void
    {
        $svc = app(DigitalSignatureService::class);
        $signer = User::factory()->create();

        $this->assertNull($svc->documentFooter('App\\Models\\VehicleRequest', 77));

        foreach (['aaa', 'bbb'] as $token) {
            DigitalSignature::create([
                'signable_type' => 'App\\Models\\VehicleRequest', 'signable_id' => 77, 'signer_id' => $signer->id,
                'document_hash' => 'h', 'signature' => 's', 'signature_type' => 'hmac',
                'verification_token' => $token.'-token', 'document_title' => 'Vehicle Request',
                'signed_at' => now(),
            ]);
        }

        $footer = $svc->documentFooter('App\\Models\\VehicleRequest', 77);

        $this->assertSame(2, $footer['count']);
        $this->assertNotEmpty($footer['qr']);

        $html = view('partials.signature.verify-footer', ['footer' => $footer, 'reference' => 'Vehicle Request #77'])->render();
        $this->assertStringContainsString('Digitally Signed Document', $html);
        $this->assertStringContainsString('2 digital signatures on record', $html);

        $this->assertSame('', trim(view('partials.signature.verify-footer', ['footer' => null])->render()));
    }

    public function test_signed_image_puts_the_label_in_the_same_row_right_after_the_image(): void
    {
        $html = view('partials.signature.signed-image', [
            'image' => 'data:image/png;base64,AAAA', 'signedAt' => Carbon::parse('2026-10-13 09:30:00', 'Asia/Manila'),
        ])->render();

        // image cell first, label cell second, and the row is not closed between them
        $img   = strpos($html, '<img');
        $label = strpos($html, 'Digitally signed');
        $this->assertNotFalse($img);
        $this->assertGreaterThan($img, $label);
        $this->assertStringNotContainsString('</tr>', substr($html, $img, $label - $img));
        $this->assertStringContainsString('Oct 13, 2026 · 9:30 AM', $html);
    }

    public function test_signed_image_handles_label_only_image_only_and_reserved_empty_box(): void
    {
        $labelOnly = view('partials.signature.signed-image', ['signed' => true])->render();
        $this->assertStringContainsString('Digitally signed', $labelOnly);
        $this->assertStringNotContainsString('<img', $labelOnly);

        $imageOnly = view('partials.signature.signed-image', ['image' => 'data:image/png;base64,AAAA'])->render();
        $this->assertStringContainsString('<img', $imageOnly);
        $this->assertStringNotContainsString('Digitally signed', $imageOnly);

        $this->assertSame('', trim(view('partials.signature.signed-image', [])->render()));
        $this->assertStringContainsString('height:18mm', view('partials.signature.signed-image', ['boxHeight' => '18mm'])->render());
    }
}
