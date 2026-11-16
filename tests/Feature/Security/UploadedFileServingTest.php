<?php

namespace Tests\Feature\Security;

use App\Models\Permission;
use App\Models\Role;
use App\Models\TravelAttachment;
use App\Models\TravelRequest;
use App\Models\User;
use App\Support\SafeFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Security audit 2026-11-15: travel attachments and DTS scans were stored with a CLIENT-supplied mime type and served inline,
 * so an uploaded .html ran as script on the app's own origin (stored XSS against whoever opened it, e.g. an approver).
 */
class UploadedFileServingTest extends TestCase
{
    use RefreshDatabase;

    private const HTML = '<html><body><script>fetch("/profile")</script></body></html>';
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
    // smallest valid PNG
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private function traveler(): User
    {
        $u = User::factory()->create();
        $role = Role::create(['name' => 'Trav_'.uniqid()]);
        foreach (['travel.view', 'travel.create'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Travel', 'description' => $name])->id);
        }
        $u->roles()->attach($role->id);

        return $u->fresh();
    }

    private function makeTravel(User $u): TravelRequest
    {
        return TravelRequest::forceCreate(['traveler_id' => $u->id, 'created_by' => $u->id, 'status' => 'draft', 'purpose' => 'x', 'destination' => 'x', 'origin' => 'x', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02']);
    }

    public function test_safe_file_never_serves_html_or_svg_inline(): void
    {
        foreach ([self::HTML, self::SVG] as $bytes) {
            $h = SafeFile::headers($bytes, 'evil.html');
            $this->assertSame('application/octet-stream', $h['Content-Type']);
            $this->assertStringStartsWith('attachment', $h['Content-Disposition']);
            $this->assertSame('nosniff', $h['X-Content-Type-Options']);
            $this->assertTrue(SafeFile::isDangerous($bytes));
        }
    }

    public function test_safe_file_serves_real_pdf_and_png_inline_with_sniffed_type(): void
    {
        $png = SafeFile::headers(base64_decode(self::PNG_B64), 'a.png');
        $this->assertSame('image/png', $png['Content-Type']);
        $this->assertStringStartsWith('inline', $png['Content-Disposition']);

        $pdf = SafeFile::headers("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF", 'a.pdf');
        $this->assertSame('application/pdf', $pdf['Content-Type']);
    }

    public function test_stored_html_travel_attachment_is_not_rendered_in_the_browser(): void
    {
        Storage::fake('s3');
        $u = $this->traveler();
        $travel = $this->makeTravel($u);
        Storage::disk('s3')->put('travel/1/evil.html', self::HTML);
        $att = TravelAttachment::create(['travel_request_id' => $travel->id, 'type' => 'other', 'file_name' => 'evil.html', 'mime_type' => 'text/html', 's3_key' => 'travel/1/evil.html', 'uploaded_by' => $u->id]);

        $res = $this->actingAs($u)->get("/travel/{$travel->id}/attachments/{$att->id}");

        $res->assertOk();
        $this->assertStringNotContainsString('text/html', (string) $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
    }

    public function test_uploading_html_as_a_travel_attachment_is_refused(): void
    {
        Storage::fake('s3');
        $u = $this->traveler();
        $travel = $this->makeTravel($u);

        $this->actingAs($u)->post("/travel/{$travel->id}/attachments", [
            'type' => 'other', 'file_name' => 'evil.html', 'mime_type' => 'application/pdf',
            'file_base64' => 'data:application/pdf;base64,'.base64_encode(self::HTML),
        ])->assertRedirect()->assertSessionHasErrors('file_base64');

        $this->assertSame(0, TravelAttachment::count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_a_real_png_travel_attachment_still_uploads_and_shows_inline(): void
    {
        Storage::fake('s3');
        $u = $this->traveler();
        $travel = $this->makeTravel($u);

        $this->actingAs($u)->post("/travel/{$travel->id}/attachments", [
            'type' => 'receipt', 'file_name' => 'receipt.png', 'file_base64' => 'data:image/png;base64,'.self::PNG_B64,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $att = TravelAttachment::firstOrFail();
        $res = $this->actingAs($u)->get("/travel/{$travel->id}/attachments/{$att->id}");
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
    }
}
