<?php

namespace App\Services\StudentSignature;

use App\Models\Student;
use App\Models\StudentSignatureCredential;
use App\Models\StudentSignatureImage;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Validates, cleans and stores a student's signature image (drawn or uploaded PNG).
 * Stricter than the employee upload: students are minors and the image goes on official forms.
 */
class StudentSignatureImageService
{
    public const MAX_BYTES = 1048576;
    private const MIN_PX = 60;
    private const MAX_PX = 4000;
    private const WORK_PX = 1000;       // decoded images are scaled down to this before pixel scans
    private const PAPER_CAP = 225;      // paper threshold never goes above this (pure-white scans)
    private const PAPER_MARGIN = 30;    // pixels within this much of the paper brightness are paper
    private const MIN_PAPER = 110;      // a darker image has no paper to remove: it is a photo
    private const NOISE_RATIO = 0.4;    // more opaque pixels than this after clean-up = a photo, not a signature
    private const MIN_INK_PIXELS = 40;
    private const MIN_INK_WIDTH = 12;

    public function __construct(private readonly DigitalSignatureService $signatures) {}

    public function validate(string $dataUri): string
    {
        $prefix = 'data:image/png;base64,';
        if (! str_starts_with($dataUri, $prefix)) {
            $this->fail('Use a PNG image.');
        }
        $bytes = base64_decode(substr($dataUri, strlen($prefix)), true);
        if ($bytes === false || $bytes === '') {
            $this->fail('That image could not be read. Use a PNG image.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            $this->fail('Use a PNG image under 1 MB.');
        }
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $this->fail('That file is not a real PNG image.');
        }
        // Declared dimensions are checked from the header alone, before anything is decoded.
        $info = @getimagesizefromstring($bytes);
        if (! $info || $info['mime'] !== 'image/png') {
            $this->fail('That file is not a real PNG image.');
        }
        if ($info[0] < self::MIN_PX || $info[1] < self::MIN_PX || $info[0] > self::MAX_PX || $info[1] > self::MAX_PX) {
            $this->fail('The image must be between '.self::MIN_PX.' and '.self::MAX_PX.' pixels on each side.');
        }

        return $bytes;
    }

    public function store(Student $student, string $dataUri, string $source): StudentSignatureImage
    {
        if (! in_array($source, ['drawn', 'uploaded'], true)) {
            throw new \InvalidArgumentException('source must be drawn or uploaded');
        }

        $normalized = $this->signatures->normalizeSignatureImage($this->prepare($this->validate($dataUri)));
        if ($normalized === null) {
            $this->fail('That image could not be processed. Please redraw it or upload a cleaner image.');
        }

        $key = 'student-signatures/'.$student->id.'_'.(int) (microtime(true) * 1000).'.png';
        Storage::disk('s3')->put($key, $normalized, ['ContentType' => 'image/png']);

        return DB::transaction(function () use ($student, $key, $normalized, $source) {
            $credential = StudentSignatureCredential::firstOrCreate(['student_id' => $student->id]);
            if ($credential->signature_image_id) {
                StudentSignatureImage::whereKey($credential->signature_image_id)->update(['superseded_at' => now()]);
            }
            $image = StudentSignatureImage::create([
                'student_id' => $student->id,
                's3_key' => $key,
                'source' => $source,
                'sha256' => hash('sha256', $normalized),
            ]);
            $credential->update(['signature_image_id' => $image->id]);

            return $image;
        });
    }

    /** Clears the pointer only: files and history rows stay (earlier signed forms may reference them). */
    public function remove(Student $student): void
    {
        StudentSignatureCredential::where('student_id', $student->id)->update(['signature_image_id' => null]);
    }

    public function current(Student $student): ?StudentSignatureImage
    {
        $id = StudentSignatureCredential::where('student_id', $student->id)->value('signature_image_id');

        return $id ? StudentSignatureImage::find($id) : null;
    }

    public function dataUri(?StudentSignatureImage $image): ?string
    {
        if (! $image || ! Storage::disk('s3')->exists($image->s3_key)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(Storage::disk('s3')->get($image->s3_key));
    }

    /**
     * Decodes (already size-checked), scales down, makes paper-white transparent on opaque uploads, and rejects
     * photos (too much left opaque) and blanks/dots (too little ink). Returns PNG bytes for normalization.
     */
    private function prepare(string $bytes): string
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            $this->fail('That image could not be read. Use a PNG image.');
        }
        if (! imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        if (max(imagesx($src), imagesy($src)) > self::WORK_PX) {
            $src = imagescale($src, imagesx($src) >= imagesy($src) ? self::WORK_PX : (int) round(imagesx($src) * self::WORK_PX / imagesy($src)));
        }
        $w = imagesx($src);
        $h = imagesy($src);

        $hasAlpha = false;
        for ($y = 0; $y < $h && ! $hasAlpha; $y += 2) {
            for ($x = 0; $x < $w; $x += 2) {
                if (((imagecolorat($src, $x, $y) >> 24) & 0x7F) >= 100) {
                    $hasAlpha = true;
                    break;
                }
            }
        }

        $work = $src;
        if (! $hasAlpha) {
            // Paper is rarely pure white in a photo or scan: estimate its brightness (85th percentile of
            // luminance, since paper dominates a signature image) and treat pixels near it as paper.
            $hist = array_fill(0, 256, 0);
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $rgba = imagecolorat($src, $x, $y);
                    $hist[(int) ((((($rgba >> 16) & 0xFF) * 299) + ((($rgba >> 8) & 0xFF) * 587) + (($rgba & 0xFF) * 114)) / 1000)]++;
                }
            }
            $seen = 0;
            $paper = 255;
            foreach ($hist as $lum => $n) {
                $seen += $n;
                if ($seen >= 0.85 * $w * $h) {
                    $paper = $lum;
                    break;
                }
            }
            if ($paper < self::MIN_PAPER) {
                $this->fail('That image looks like a photo. Please redraw your signature or upload a cleaner image.');
            }
            $threshold = min(self::PAPER_CAP, $paper - self::PAPER_MARGIN);

            $work = imagecreatetruecolor($w, $h);
            imagesavealpha($work, true);
            imagealphablending($work, false);
            imagefill($work, 0, 0, imagecolorallocatealpha($work, 0, 0, 0, 127));
            $opaque = 0;
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $rgba = imagecolorat($src, $x, $y);
                    $r = ($rgba >> 16) & 0xFF;
                    $g = ($rgba >> 8) & 0xFF;
                    $b = $rgba & 0xFF;
                    if ((int) (($r * 299 + $g * 587 + $b * 114) / 1000) >= $threshold) {
                        continue; // paper
                    }
                    imagesetpixel($work, $x, $y, imagecolorallocatealpha($work, $r, $g, $b, 0));
                    $opaque++;
                }
            }
            if ($opaque / ($w * $h) > self::NOISE_RATIO) {
                $this->fail('That image looks like a photo. Please redraw your signature or upload a cleaner image.');
            }
        }

        [$ink, $minX, $maxX] = $this->ink($work, $w, $h);
        if ($ink < self::MIN_INK_PIXELS || ($maxX - $minX + 1) < self::MIN_INK_WIDTH) {
            $this->fail('That image looks blank. Please draw or upload your signature.');
        }

        imagesavealpha($work, true);
        ob_start();
        imagepng($work);
        $png = (string) ob_get_clean();

        return $png;
    }

    /** @return array{0:int,1:int,2:int} [ink pixel count, min x, max x] — ink = visible and not near-white. */
    private function ink(\GdImage $img, int $w, int $h): array
    {
        $count = 0;
        $minX = $w;
        $maxX = -1;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($img, $x, $y);
                if ((($rgba >> 24) & 0x7F) >= 120) {
                    continue;
                }
                if ((($rgba >> 16) & 0xFF) >= 245 && (($rgba >> 8) & 0xFF) >= 245 && ($rgba & 0xFF) >= 245) {
                    continue;
                }
                $count++;
                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
            }
        }

        return [$count, $minX, $maxX];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['signature_base64' => $message]);
    }
}
