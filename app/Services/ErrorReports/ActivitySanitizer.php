<?php

namespace App\Services\ErrorReports;

/**
 * The browser's "what just happened" buffer is untrusted input that is stored and later shown to the AI.
 * Keep only the known event shapes and clamp every field, so nothing else can ride along.
 */
class ActivitySanitizer
{
    /** @param array<int,mixed> $events @return array<int,array<string,mixed>> */
    public function clean(array $events): array
    {
        $out = [];
        foreach (array_slice($events, 0, 20) as $e) {
            if (! is_array($e)) {
                continue;
            }
            $clean = match ($e['t'] ?? null) {
                'route'    => ['t' => 'route', 'path' => $this->str($e['path'] ?? '', 300)],
                'click'    => ['t' => 'click', 'label' => $this->str($e['label'] ?? '', 60)],
                'js_error' => ['t' => 'js_error', 'message' => $this->str($e['message'] ?? '', 200)],
                'offline', 'online' => ['t' => $e['t']],
                'request'  => [
                    't'         => 'request',
                    'method'    => strtoupper($this->str($e['method'] ?? 'GET', 10)),
                    'path'      => $this->str($e['path'] ?? '', 300),
                    'status'    => (int) ($e['status'] ?? 0),
                    'ms'        => (int) ($e['ms'] ?? 0),
                    'requestId' => isset($e['requestId']) && is_string($e['requestId']) ? $this->str($e['requestId'], 64) : null,
                    'fields'    => collect(is_array($e['fields'] ?? null) ? $e['fields'] : [])
                        ->filter(fn ($f) => is_string($f))->map(fn ($f) => $this->str($f, 100))->take(20)->values()->all(),
                ],
                default => null,
            };
            if ($clean) {
                if (isset($e['at']) && is_numeric($e['at'])) {
                    $clean['at'] = (int) $e['at'];
                }
                $out[] = $clean;
            }
        }

        return $out;
    }

    private function str(mixed $v, int $max): string
    {
        return mb_substr(is_scalar($v) ? (string) $v : '', 0, $max);
    }
}
