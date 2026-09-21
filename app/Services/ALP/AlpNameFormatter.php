<?php

namespace App\Services\ALP;

use App\Models\User;

/**
 * Formats names for official ALP QMS printouts: ALL CAPS, "FIRST M. LAST"
 * order. Display-only — never persisted, and intentionally not applied to
 * the shared `full_name` model accessor (used across registrar, clearance,
 * class records, etc. in "Last, First Middle" order for those contexts).
 */
class AlpNameFormatter
{
    /**
     * Accepts either "Last, First Middle" (the model `full_name` accessor
     * format) or a plain "First Middle Last" string, and returns
     * "FIRST M. LAST" in majuscule. Given names may be more than one word
     * (e.g. "Jan Grenechaux") — only the last token of the "First Middle"
     * segment is treated as the middle name/initial; everything before it
     * is kept together as the full given name.
     *
     * When $user is given and carries a pre-/post-nominal title (e.g. "Dr.",
     * "PhD"), it is appended in its original case — titles are not part of
     * the majuscule name itself, matching how they print on the official
     * PSHS forms (e.g. "JAN GRENECHAUX V. BOHOL, PhD").
     */
    public static function format(?string $name, ?User $user = null): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        if (str_contains($name, ',')) {
            [$last, $rest] = array_map('trim', explode(',', $name, 2));
            $givenParts = array_values(array_filter(explode(' ', $rest)));
        } else {
            $parts = array_values(array_filter(explode(' ', $name)));
            $last = array_pop($parts) ?? '';
            $givenParts = $parts;
        }

        $middleToken = count($givenParts) > 1 ? array_pop($givenParts) : null;
        $first = implode(' ', $givenParts);
        $middleInitial = $middleToken ? mb_substr(ltrim($middleToken, '.'), 0, 1).'.' : '';

        $formatted = trim(implode(' ', array_filter([$first, $middleInitial, $last])));
        $formatted = mb_strtoupper($formatted);

        return $user ? self::withTitles($formatted, $user) : $formatted;
    }

    /**
     * Surname only, in "Title Case", for salutations such as
     * "Dear Teacher Jenisan:". Accepts "Last, First Middle" or
     * "First Middle Last".
     */
    public static function surname(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        if (str_contains($name, ',')) {
            $last = trim(explode(',', $name, 2)[0]);
        } else {
            $parts = array_values(array_filter(explode(' ', $name)));
            $last = (string) array_pop($parts);
        }

        return mb_convert_case($last, MB_CASE_TITLE);
    }

    /**
     * Decorates an already-uppercased name with the user's optional
     * pre-/post-nominal titles, in their original case.
     */
    private static function withTitles(string $name, User $user): string
    {
        $pre = trim((string) $user->prenominal_title);
        $post = trim((string) $user->postnominal_title);

        if ($pre !== '') {
            $name = trim($pre.' '.$name);
        }

        if ($post !== '') {
            $name = $name !== '' ? $name.', '.$post : $post;
        }

        return $name;
    }
}
