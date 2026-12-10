<?php

namespace App\Services\Policy;

use Illuminate\Support\Str;

/** Turns policy markdown into safe HTML, and reads the choices and unfilled blanks out of it. */
class PolicyContent
{
    private const CHOICE = '/^- \(([a-z_]+)(?:\|(student|employee))?\)\s+(.+)$/m';

    private const BLANK = '/\[\[(.*?)\]\]/s';

    public function html(string $markdown): string
    {
        $html = Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return preg_replace(self::BLANK, '<mark>$1</mark>', $html);
    }

    /** @return list<string> text still waiting to be filled in, written as [[...]] */
    public function blanks(string $markdown): array
    {
        preg_match_all(self::BLANK, $markdown, $found);

        return $found[1];
    }

    /** @return list<array{purpose:string, audience:?string, html:string}> */
    public function choices(string $markdown): array
    {
        preg_match_all(self::CHOICE, $markdown, $found, PREG_SET_ORDER);

        return array_map(fn ($m) => [
            'purpose' => $m[1],
            'audience' => $m[2] ?: null,
            'html' => trim(Str::inlineMarkdown(trim($m[3]), ['html_input' => 'escape', 'allow_unsafe_links' => false])),
        ], $found);
    }

    public function withoutChoices(string $markdown): string
    {
        return trim(preg_replace(self::CHOICE, '', $markdown));
    }
}
