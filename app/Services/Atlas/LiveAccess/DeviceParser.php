<?php

namespace App\Services\Atlas\LiveAccess;

/** Coarse device, OS and browser from a user agent string. The raw string is never stored. */
class DeviceParser
{
    /** First match wins: order matters (Edge/Opera/Samsung also say "Chrome"; iOS says "Mac OS X"; Android says "Linux"). */
    private const OS = [
        'iPadOS' => '/iPad/',
        'iOS' => '/iPhone|iPod/',
        // The mobile app's network libraries name no device: okhttp is Android, CFNetwork is iOS.
        'Android' => '/Android|okhttp/i',
        'Windows' => '/Windows/',
        'ChromeOS' => '/CrOS/',
        'macOS' => '/Macintosh|Mac OS X/',
        'iOS ' => '/CFNetwork|Darwin/',
        'Linux' => '/Linux/',
    ];

    private const BROWSERS = [
        'Edge' => '/Edg(e|A|iOS)?\//',
        'Opera' => '/OPR\/|Opera/',
        'Samsung Internet' => '/SamsungBrowser/',
        'Firefox' => '/Firefox\/|FxiOS/',
        'Chrome' => '/Chrome\/|CriOS/',
        'Safari' => '/Safari\//',
    ];

    /** @return array{device:string, os:string, browser:string} */
    public function parse(?string $userAgent): array
    {
        $ua = (string) $userAgent;
        $os = trim($this->first(self::OS, $ua) ?? 'Unknown'); // 'iOS ' is the second iOS rule

        $device = match (true) {
            $os === 'iPadOS' => 'tablet',
            $os === 'iOS' => 'phone',
            $os === 'Android' => str_contains($ua, 'Mobile') || stripos($ua, 'okhttp') !== false ? 'phone' : 'tablet',
            $os !== 'Unknown' => 'desktop',
            default => 'unknown',
        };

        return ['device' => $device, 'os' => $os, 'browser' => $this->first(self::BROWSERS, $ua) ?? 'Other'];
    }

    private function first(array $patterns, string $ua): ?string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $name;
            }
        }

        return null;
    }
}
