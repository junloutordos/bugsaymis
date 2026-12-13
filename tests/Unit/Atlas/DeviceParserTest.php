<?php

namespace Tests\Unit\Atlas;

use App\Services\Atlas\LiveAccess\DeviceParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DeviceParserTest extends TestCase
{
    public static function agents(): array
    {
        $wk = 'AppleWebKit/537.36 (KHTML, like Gecko)';

        return [
            'windows chrome' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$wk} Chrome/131.0 Safari/537.36", 'desktop', 'Windows', 'Chrome'],
            'windows edge' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$wk} Chrome/131.0 Safari/537.36 Edg/131.0", 'desktop', 'Windows', 'Edge'],
            'mac safari' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15', 'desktop', 'macOS', 'Safari'],
            'iphone safari' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', 'phone', 'iOS', 'Safari'],
            'iphone chrome' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/131.0 Mobile/15E148 Safari/604.1', 'phone', 'iOS', 'Chrome'],
            'ipad' => ['Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', 'tablet', 'iPadOS', 'Safari'],
            'android phone' => ["Mozilla/5.0 (Linux; Android 14; Pixel 8) {$wk} Chrome/131.0 Mobile Safari/537.36", 'phone', 'Android', 'Chrome'],
            'android tablet' => ["Mozilla/5.0 (Linux; Android 14; SM-X710) {$wk} Chrome/131.0 Safari/537.36", 'tablet', 'Android', 'Chrome'],
            'samsung' => ["Mozilla/5.0 (Linux; Android 14; SM-S918B) {$wk} SamsungBrowser/25.0 Chrome/121.0 Mobile Safari/537.36", 'phone', 'Android', 'Samsung Internet'],
            'linux firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'desktop', 'Linux', 'Firefox'],
            'app on android' => ['okhttp/4.12.0', 'phone', 'Android', 'Other'],
            'app on ios' => ['AtlasGo/15 CFNetwork/1568.100.1 Darwin/24.0.0', 'phone', 'iOS', 'Other'],
            'null' => [null, 'unknown', 'Unknown', 'Other'],
            'empty' => ['', 'unknown', 'Unknown', 'Other'],
        ];
    }

    #[DataProvider('agents')]
    public function test_parses_common_agents(?string $ua, string $device, string $os, string $browser): void
    {
        $this->assertSame(compact('device', 'os', 'browser'), (new DeviceParser)->parse($ua));
    }
}
