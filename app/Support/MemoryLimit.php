<?php

namespace App\Support;

class MemoryLimit
{
    /**
     * Raise memory_limit to at least $minimum (e.g. '256M') for a heavy PDF build — never lowers a limit
     * that is already higher or unlimited. A bare ini_set('memory_limit', '256M') also SHRINKS a larger
     * limit for the rest of the process, which exhausts memory in long-lived workers and test runs.
     */
    public static function atLeast(string $minimum): void
    {
        $current = ini_get('memory_limit');
        if ($current === '-1' || $current === false) {
            return;
        }

        if (self::bytes($current) < self::bytes($minimum)) {
            ini_set('memory_limit', $minimum);
        }
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
