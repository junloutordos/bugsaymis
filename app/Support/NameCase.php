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
}
