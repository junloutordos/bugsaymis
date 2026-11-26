<?php

namespace Tests\Feature\ALP;

use App\Services\ALP\AlpPdfService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A big club's accreditation package (many members, base64 signature images repeated on every form)
 * exceeds mPDF's default 1,000,000-character WriteHTML limit and used to 500.
 */
class AlpLargePackagePdfTest extends TestCase
{
    private function render(string $html): string
    {
        $m = new ReflectionMethod(AlpPdfService::class, 'render');
        $m->setAccessible(true);

        return $m->invoke(app(AlpPdfService::class), $html);
    }

    public function test_html_over_one_million_characters_still_renders_a_pdf(): void
    {
        $row = '<p style="margin:0">Robotics Enthusiasts accreditation row '.str_repeat('x', 80).'</p>';
        $html = '<html><body>'.str_repeat($row, 12000).'</body></html>';
        $this->assertGreaterThan(1000000, strlen($html));

        $pdf = $this->render($html);

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_pcre_backtrack_limit_is_restored_after_rendering(): void
    {
        $before = ini_get('pcre.backtrack_limit');

        $this->render('<html><body><p>small</p></body></html>');

        $this->assertSame($before, ini_get('pcre.backtrack_limit'));
    }
}
