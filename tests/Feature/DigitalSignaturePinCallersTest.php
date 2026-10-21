<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * DigitalSignaturePin shows "No signature image set" unless the page passes the signer's signature in. Forgetting
 * the prop made that warning appear for EVERY user (class record modals 2026-10-14, Work Substitution Plans
 * 2026-10-21), so every page that renders the modal must pass it.
 */
class DigitalSignaturePinCallersTest extends TestCase
{
    public function test_every_page_that_renders_the_pin_modal_passes_the_signature(): void
    {
        $missing = [];
        foreach ((new Finder())->files()->in(resource_path('js'))->name('*.vue') as $file) {
            $source = $file->getContents();
            preg_match_all('/<DigitalSignaturePin\b(.*?)\/?>/s', $source, $tags);
            foreach ($tags[1] as $attributes) {
                if (! preg_match('/(:|v-bind:)(signature-uri|signatureUri)\b/', $attributes)) {
                    $missing[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)),
            'These pages render <DigitalSignaturePin> without :signature-uri, so it will wrongly say no signature is set.');
    }
}
