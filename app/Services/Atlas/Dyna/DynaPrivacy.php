<?php

namespace App\Services\Atlas\Dyna;

/**
 * Keeps students' private details on the screen and out of speech.
 *
 * A tool puts identifying details under a `pii` key and marks private card columns with `'private' => true`. In a voice
 * session the model never sees `pii`, and any private value that still appears in the spoken answer is replaced, so
 * Dyna says "a student shown on screen" while the full table stays on the person's screen.
 */
class DynaPrivacy
{
    private const REPLACEMENT = 'a student shown on screen';

    /** Words too common to treat as a name part when scrubbing. */
    private const COMMON = ['the', 'and', 'with', 'from', 'for', 'dela', 'delos', 'del', 'de', 'los', 'san', 'santa', 'santo', 'student', 'students'];

    /** What the model is allowed to see for a tool result. */
    public function forModel(array $output, bool $voice): array
    {
        if (! $voice || (! array_key_exists('pii', $output) && empty($output['private_keys']))) {
            unset($output['private_keys']);

            return $output;
        }

        foreach ($output['private_keys'] ?? [] as $key) {
            unset($output[$key]); // sections a tool marked as private (for example an employee's personal details)
        }
        unset($output['pii'], $output['private_keys']);
        $output['privacy'] = 'Student details are withheld from speech. They are shown on the screen: do not say names, numbers or contacts aloud, only counts and summaries, and say the details are on screen.';

        return $output;
    }

    /**
     * @param  array<string,mixed>  $output  a tool result
     * @param  array<int,array<string,mixed>>  $cards  the cards it drew
     * @return list<string> the private strings to keep out of speech
     */
    public function collect(array $output, array $cards = []): array
    {
        $values = [];
        $sections = array_filter(array_merge([$output['pii'] ?? null], array_map(fn ($k) => $output[$k] ?? null, $output['private_keys'] ?? [])));
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            array_walk_recursive($section, function ($v) use (&$values) {
                if (is_string($v) && trim($v) !== '') {
                    $values[] = trim($v);
                } elseif (is_int($v) || is_float($v)) {
                    $values[] = (string) $v;
                }
            });
        }
        foreach ($cards as $card) {
            $privateKeys = collect($card['columns'] ?? [])->filter(fn ($c) => ! empty($c['private']))->pluck('key')->all();
            foreach ($card['rows'] ?? [] as $row) {
                foreach ($privateKeys as $key) {
                    if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
                        $values[] = trim((string) $row[$key]);
                    }
                }
            }
        }

        return array_values(array_unique($values));
    }

    /** Replaces private values (and the separate words of a name) in a spoken answer. */
    public function scrub(string $text, array $values): string
    {
        $needles = [];
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v === '') {
                continue;
            }
            $needles[] = $v;
            // The words of a name, so "Juan" or "Cruz" alone cannot slip through.
            if (preg_match('/[A-Za-z]/', $v) && str_contains($v, ' ')) {
                foreach (preg_split('/[\s,.]+/', $v) as $word) {
                    if (mb_strlen($word) >= 4 && ! in_array(mb_strtolower($word), self::COMMON, true)) {
                        $needles[] = $word;
                    }
                }
            }
        }
        if ($needles === []) {
            return $text;
        }

        usort($needles, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/(?<![\p{L}\p{N}])('.implode('|', array_map(fn ($n) => preg_quote($n, '/'), array_unique($needles))).')(?![\p{L}\p{N}])/iu';

        $clean = preg_replace($pattern, self::REPLACEMENT, $text) ?? $text;

        // Two replacements side by side read badly.
        return preg_replace('/(?:'.preg_quote(self::REPLACEMENT, '/').')(?:[\s,]+(?:and\s+)?'.preg_quote(self::REPLACEMENT, '/').')+/i', self::REPLACEMENT, $clean) ?? $clean;
    }
}
