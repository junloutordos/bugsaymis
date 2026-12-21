<?php

namespace App\Support;

class NameCase
{
    /** Student name columns that are stored in ALL CAPS. */
    public const STUDENT_FIELDS = ['lastname', 'firstname', 'middlename'];

    public static function upper(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $value)));
    }

    /** Uppercase the student name keys present in $data, leaving everything else untouched. */
    public static function upperFields(array $data, array $fields = self::STUDENT_FIELDS): array
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::upper($data[$field]);
            }
        }

        return $data;
    }

    /** Words that stay lower case inside a committee name (not as its first word). */
    private const SMALL_WORDS = ['of', 'and', 'the', 'for', 'in', 'on', 'to', 'at', 'by', 'a', 'an', 'as', 'or', 'with'];

    /**
     * A committee name in Title Case: "HAZARD ALLOWANCE COMMITTEE" -> "Hazard Allowance Committee".
     * Acronyms from config('committees.name_acronyms'), Roman numerals, single letters and words with digits or
     * periods keep their capitals. A name that already contains a lower-case letter was typed with care and is
     * returned as it is (only spacing is tidied).
     */
    public static function committee(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $name = trim(preg_replace('/\s+/u', ' ', $value));
        if ($name === '' || preg_match('/\p{Ll}/u', $name)) {
            return $name;
        }

        $acronyms = [];
        foreach ((array) config('committees.name_acronyms', []) as $word) {
            $acronyms[mb_strtoupper($word)] = $word;
        }

        $out = [];
        foreach (explode(' ', $name) as $position => $word) {
            $parts = preg_split('/([\-\/])/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1 || $part === '') {
                    continue;
                }
                $parts[$i] = self::committeeWord($part, $acronyms, count($parts) === 1 && $position > 0);
            }
            $out[] = implode('', $parts);
        }

        return implode(' ', $out);
    }

    private static function committeeWord(string $word, array $acronyms, bool $mayBeSmall): string
    {
        // Brackets and punctuation around a word are kept; only the letters inside are judged.
        if (! preg_match('/^([^\p{L}\p{N}]*)(.*?)([^\p{L}\p{N}.]*)$/u', $word, $m) || $m[2] === '') {
            return $word;
        }
        [, $lead, $core, $tail] = $m;
        $key = mb_strtoupper($core);

        $kept = match (true) {
            isset($acronyms[$key]) => $acronyms[$key],
            preg_match('/[0-9.]/u', $core) === 1 => $key,                               // T.R., 2026, K12
            mb_strlen($core) === 1 => $key,                                              // "Committee A"
            preg_match('/^[IVX]{2,4}$/u', $key) === 1 => $key,                           // II, III, IV
            default => null,
        };
        if ($kept !== null) {
            return $lead.$kept.$tail;
        }

        $lower = mb_strtolower($core);
        if ($mayBeSmall && in_array($lower, self::SMALL_WORDS, true)) {
            return $lead.$lower.$tail;
        }

        return $lead.mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1).$tail;
    }
}
