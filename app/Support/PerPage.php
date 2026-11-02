<?php

namespace App\Support;

/**
 * Rows-per-page for datatables. Honours `?per_page=` (5..$max), remembers the choice in the
 * session per route so paging/filtering keeps the size, and falls back to the page's default.
 */
class PerPage
{
    /** The size resolved most recently in this request (shared to the page so the pager knows it). */
    private static ?int $last = null;

    public static function last(): ?int
    {
        return self::$last;
    }

    public static function resolve(int $default = 15, int $max = 100): int
    {
        $request = request();
        $hasSession = $request->hasSession();
        $key = 'per_page.' . ($request->route()?->getName() ?? $request->path());

        if ($request->has('per_page')) {
            $n = (int) $request->input('per_page');
            if ($n >= 5 && $n <= $max) {
                if ($hasSession) {
                    $request->session()->put($key, $n);
                }

                return self::$last = $n;
            }
        }

        if ($hasSession) {
            $saved = (int) $request->session()->get($key, 0);
            if ($saved >= 5 && $saved <= $max) {
                return self::$last = $saved;
            }
        }

        return self::$last = $default;
    }
}
