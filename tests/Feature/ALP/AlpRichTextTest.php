<?php

namespace Tests\Feature\ALP;

use App\Services\ALP\AlpRichText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlpRichTextTest extends TestCase
{
    public function test_plain_text_becomes_one_paragraph_per_line(): void
    {
        $this->assertSame('<p>First</p><p>Second &amp; third</p>', AlpRichText::clean("First\n\nSecond & third"));
    }

    public function test_allowed_formatting_is_kept(): void
    {
        $html = '<p style="text-align:justify">A <strong>b</strong> <em>c</em> <u>d</u></p><ul><li>x</li></ul><ol><li>y</li></ol>';

        $this->assertSame($html, AlpRichText::clean($html));
    }

    #[DataProvider('hostileInputs')]
    public function test_hostile_markup_is_stripped(string $input, string $mustNotContain): void
    {
        $out = AlpRichText::clean($input);

        $this->assertStringNotContainsStringIgnoringCase($mustNotContain, $out);
    }

    public static function hostileInputs(): array
    {
        return [
            'script' => ['<p>ok</p><script>alert(1)</script>', 'script'],
            'image file read' => ['<p>x</p><img src="/etc/passwd">', 'img'],
            'image onerror' => ['<img src=x onerror=alert(1)>', 'onerror'],
            'link' => ['<a href="javascript:alert(1)">go</a>', 'href'],
            'style attr' => ['<p style="background:url(file:///etc/passwd)">x</p>', 'url('],
            'iframe' => ['<iframe src="http://evil"></iframe>', 'iframe'],
            'class attr' => ['<p class="x" onclick="y()">z</p>', 'onclick'],
        ];
    }

    public function test_headings_and_divs_degrade_to_paragraphs(): void
    {
        $this->assertSame('<p>Title</p><p>Body</p>', AlpRichText::clean('<h2>Title</h2><div>Body</div>'));
    }

    public function test_plain_length_counts_visible_text_only(): void
    {
        $this->assertSame('Hello world', AlpRichText::plain('<p><strong>Hello</strong> world</p>'));
        $this->assertSame("One\nTwo", AlpRichText::plain('<p>One</p><p>Two</p>'));
        $this->assertSame('', AlpRichText::plain('<p></p>'));
        $this->assertSame('', AlpRichText::clean(null));
    }
}
