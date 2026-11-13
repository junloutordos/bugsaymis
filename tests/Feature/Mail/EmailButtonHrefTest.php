<?php

namespace Tests\Feature\Mail;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * ERR-2026-0201: the email button double-escaped its href, so a signed link's `&` reached the
 * browser as the text `&amp;` ("?expires=1&amp;signature=..."). Laravel's `signed` middleware
 * then saw a parameter called `amp;signature` and answered 403 on every emailed Approve/Decline button.
 */
class EmailButtonHrefTest extends TestCase
{
    private const URL = 'https://mis.test/hr/gatepass/771/approve/4?expires=1795131941&signature=abc123';

    /** What a mail client decodes the href attribute to. */
    private function decodedHref(string $template): string
    {
        $html = Blade::render($template, ['u' => self::URL]);
        preg_match('/<a href="([^"]*)"/', $html, $m);

        return html_entity_decode($m[1] ?? '', ENT_QUOTES);
    }

    public function test_button_href_from_a_blade_attribute_decodes_to_the_exact_signed_url(): void
    {
        $this->assertSame(self::URL, $this->decodedHref('<x-email.button href="{{ $u }}">Approve</x-email.button>'));
    }

    public function test_button_href_from_a_bound_attribute_decodes_to_the_exact_signed_url(): void
    {
        $this->assertSame(self::URL, $this->decodedHref('<x-email.button :href="$u">Approve</x-email.button>'));
    }
}
