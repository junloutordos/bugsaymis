<?php

namespace App\Mail\Support;

use Illuminate\Mail\Events\MessageSending;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Inlines <style> rules into element style attributes just before an email is
 * sent. Gmail (non-Google accounts, some apps) and Outlook desktop drop or
 * ignore <head> styles, so without this the Atlas email layout renders unstyled.
 *
 * @media rules cannot be inlined; the original <style> block is left in <head>
 * so clients that support it still get the responsive overrides.
 */
class InlineEmailCss
{
    public function __construct(private CssToInlineStyles $inliner) {}

    public function handle(MessageSending $event): void
    {
        $html = $event->message->getHtmlBody();

        if (! is_string($html) || ! str_contains($html, '<style') || str_contains($html, 'data-css-inlined')) {
            return;
        }

        preg_match_all('#<style[^>]*>(.*?)</style>#is', $html, $matches);
        $css = trim(implode("\n", $matches[1]));

        if ($css === '') {
            return;
        }

        $inlined = $this->inliner->convert($html, $css);
        $inlined = preg_replace('/<body\b/i', '<body data-css-inlined="1"', $inlined, 1);

        $event->message->html($inlined);
    }
}
