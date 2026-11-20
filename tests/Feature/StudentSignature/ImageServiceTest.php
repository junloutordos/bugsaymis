<?php

namespace Tests\Feature\StudentSignature;

use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureImage;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ImageServiceTest extends TestCase
{
    use MakesStudentSignatureFixtures, RefreshDatabase;

    private StudentSignatureImageService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        $this->svc = app(StudentSignatureImageService::class);
    }

    private function assertRejected(string $dataUri): void
    {
        try {
            $this->svc->validate($dataUri);
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('signature_base64', $e->errors());
        }
    }

    public function test_accepts_a_drawn_png_and_stores_it_privately(): void
    {
        $student = $this->makeSigStudent();

        $image = $this->svc->store($student, $this->strokePng(), 'drawn');

        $this->assertSame('drawn', $image->source);
        $this->assertSame(64, strlen($image->sha256));
        Storage::disk('s3')->assertExists($image->s3_key);
        $this->assertMatchesRegularExpression('#^student-signatures/'.$student->id.'_\d+\.png$#', $image->s3_key);
        $this->assertSame($image->id, StudentSignatureCredential::where('student_id', $student->id)->value('signature_image_id'));
        $this->assertStringStartsWith('data:image/png;base64,', $this->svc->dataUri($this->svc->current($student)));
    }

    public function test_replacing_keeps_the_old_file_and_supersedes_it(): void
    {
        $student = $this->makeSigStudent();
        $first = $this->svc->store($student, $this->strokePng(), 'drawn');
        $this->travel(2)->seconds();
        $second = $this->svc->store($student, $this->strokePng(), 'uploaded');

        Storage::disk('s3')->assertExists($first->s3_key);
        Storage::disk('s3')->assertExists($second->s3_key);
        $this->assertNotNull($first->fresh()->superseded_at);
        $this->assertNull($second->fresh()->superseded_at);
        $this->assertSame($second->id, $this->svc->current($student)->id);
    }

    public function test_rejects_non_png_data_uri_prefix(): void
    {
        $this->assertRejected('data:image/jpeg;base64,'.base64_encode('x'));
    }

    public function test_rejects_jpeg_bytes_labelled_png(): void
    {
        $img = imagecreatetruecolor(200, 100);
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();

        $this->assertRejected('data:image/png;base64,'.base64_encode($jpeg));
    }

    public function test_rejects_over_1mb(): void
    {
        $this->assertRejected('data:image/png;base64,'.base64_encode(str_repeat('A', 1048577)));
    }

    public function test_rejects_declared_huge_dimensions_without_decoding(): void
    {
        $ihdr = pack('NN', 20000, 20000).chr(8).chr(2).chr(0).chr(0).chr(0);
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', $ihdr).$chunk('IEND', '');

        $this->assertRejected('data:image/png;base64,'.base64_encode($png));
    }

    public function test_rejects_a_single_pixel_dot(): void
    {
        $img = imagecreatetruecolor(300, 120);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagesetpixel($img, 150, 60, imagecolorallocate($img, 0, 0, 0));

        $this->expectException(ValidationException::class);
        $this->svc->store($this->makeSigStudent(), $this->dataUriFromGd($img), 'uploaded');
    }

    public function test_rejects_an_all_transparent_png(): void
    {
        $img = imagecreatetruecolor(300, 120);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));

        try {
            $this->svc->store($this->makeSigStudent(), $this->dataUriFromGd($img), 'uploaded');
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('signature_base64', $e->errors());
        }
    }

    public function test_opaque_white_background_upload_becomes_transparent_ink(): void
    {
        $student = $this->makeSigStudent();
        $image = $this->svc->store($student, $this->strokePng('white'), 'uploaded');

        $stored = imagecreatefromstring(Storage::disk('s3')->get($image->s3_key));
        $cornerAlpha = (imagecolorat($stored, 0, 0) >> 24) & 0x7F;
        $this->assertGreaterThanOrEqual(120, $cornerAlpha, 'paper-white background must be transparent');
    }

    public function test_noisy_opaque_photo_is_rejected_with_a_redraw_message(): void
    {
        $img = imagecreatetruecolor(300, 150);
        for ($x = 0; $x < 300; $x++) {
            for ($y = 0; $y < 150; $y++) {
                $v = random_int(60, 190);
                imagesetpixel($img, $x, $y, imagecolorallocate($img, $v, $v, $v));
            }
        }

        try {
            $this->svc->store($this->makeSigStudent(), $this->dataUriFromGd($img), 'uploaded');
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cleaner', $e->errors()['signature_base64'][0]);
        }
    }

    public function test_remove_clears_the_pointer_but_keeps_history(): void
    {
        $student = $this->makeSigStudent();
        $image = $this->svc->store($student, $this->strokePng(), 'drawn');

        $this->svc->remove($student);

        $this->assertNull($this->svc->current($student));
        $this->assertNotNull(StudentSignatureImage::find($image->id));
        Storage::disk('s3')->assertExists($image->s3_key);
    }

    public function test_a_photo_of_a_signature_on_grey_paper_becomes_transparent_ink(): void
    {
        // Classroom-lit paper reads ~195-215, not pure white; ink is dark.
        $img = imagecreatetruecolor(400, 200);
        for ($x = 0; $x < 400; $x++) {
            for ($y = 0; $y < 200; $y++) {
                $v = random_int(195, 215);
                imagesetpixel($img, $x, $y, imagecolorallocate($img, $v, $v, $v - 6));
            }
        }
        $ink = imagecolorallocate($img, 25, 25, 60);
        imagesetthickness($img, 4);
        imageline($img, 40, 150, 160, 50, $ink);
        imageline($img, 160, 50, 270, 140, $ink);
        imageline($img, 270, 140, 370, 60, $ink);

        $image = $this->svc->store($this->makeSigStudent(), $this->dataUriFromGd($img), 'uploaded');

        $stored = imagecreatefromstring(Storage::disk('s3')->get($image->s3_key));
        $this->assertGreaterThanOrEqual(120, (imagecolorat($stored, 0, 0) >> 24) & 0x7F, 'grey paper must become transparent');
    }

    public function test_a_dark_image_is_still_rejected_as_a_photo(): void
    {
        $img = imagecreatetruecolor(300, 150);
        for ($x = 0; $x < 300; $x++) {
            for ($y = 0; $y < 150; $y++) {
                $v = random_int(40, 90);
                imagesetpixel($img, $x, $y, imagecolorallocate($img, $v, $v, $v));
            }
        }

        $this->expectException(ValidationException::class);
        $this->svc->store($this->makeSigStudent(), $this->dataUriFromGd($img), 'uploaded');
    }
}
