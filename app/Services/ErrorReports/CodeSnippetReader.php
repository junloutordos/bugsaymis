<?php

namespace App\Services\ErrorReports;

/** Reads a few lines of source around a failing frame for the AI. Only app/ and resources/js/ are ever read. */
class CodeSnippetReader
{
    private const ALLOWED_ROOTS = ['app/', 'resources/js/'];

    private const DENIED_SEGMENTS = ['config', 'storage', 'vendor', 'database'];

    /**
     * @param  array<int, array{file:string,line:int}>  $frames
     * @return array<int, array{file:string,start:int,lines:string}>
     */
    public function forFrames(array $frames, int $max = 3, int $context = 15): array
    {
        $out = [];
        foreach ($frames as $frame) {
            if (count($out) >= $max) {
                break;
            }
            $snippet = $this->read((string) ($frame['file'] ?? ''), (int) ($frame['line'] ?? 0), $context);
            if ($snippet) {
                $out[] = $snippet;
            }
        }

        return $out;
    }

    private function read(string $file, int $line, int $context): ?array
    {
        if (! $this->allowed($file)) {
            return null;
        }

        $path = realpath(base_path($file));
        if (! $path || ! is_file($path)) {
            return null;
        }
        // Defence against symlinks pointing outside the allowed roots.
        $inside = false;
        foreach (self::ALLOWED_ROOTS as $root) {
            $real = realpath(base_path($root));
            if ($real && str_starts_with($path, $real.DIRECTORY_SEPARATOR)) {
                $inside = true;
            }
        }
        if (! $inside) {
            return null;
        }

        $all = @file($path, FILE_IGNORE_NEW_LINES);
        if ($all === false || $all === []) {
            return null;
        }

        $start = max(1, $line - $context);
        $end = min(count($all), $line + $context);
        $lines = [];
        for ($n = $start; $n <= $end; $n++) {
            $lines[] = str_pad((string) $n, 4, ' ', STR_PAD_LEFT).' | '.$all[$n - 1];
        }

        return ['file' => $file, 'start' => $start, 'lines' => implode("\n", $lines)];
    }

    private function allowed(string $file): bool
    {
        if ($file === '' || str_contains($file, "\0") || str_contains($file, '..') || str_starts_with($file, '/')) {
            return false;
        }
        $ok = false;
        foreach (self::ALLOWED_ROOTS as $root) {
            $ok = $ok || str_starts_with($file, $root);
        }
        if (! $ok) {
            return false;
        }
        foreach (explode('/', $file) as $segment) {
            if (in_array($segment, self::DENIED_SEGMENTS, true) || str_starts_with($segment, '.env')) {
                return false;
            }
        }

        return true;
    }
}
