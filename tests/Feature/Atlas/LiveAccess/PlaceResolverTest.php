<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\HR\OnlinePunchNetworkRule;
use App\Services\Atlas\LiveAccess\PlaceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PlaceResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        OnlinePunchNetworkRule::create(['label' => 'Campus', 'cidr' => '203.0.113.0/24', 'is_active' => true]);
    }

    private function resolve(string $ip, array $headers = []): array
    {
        $server = ['REMOTE_ADDR' => $ip];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return app(PlaceResolver::class)->resolve(Request::create('/', 'GET', [], [], [], $server));
    }

    private function butuan(array $over = []): array
    {
        return $over + ['cf-ipcity' => 'Butuan', 'cf-region' => 'Caraga', 'cf-ipcountry' => 'PH', 'cf-iplatitude' => '8.94753', 'cf-iplongitude' => '125.54062'];
    }

    public function test_campus_rule_wins_over_cloudflare_headers(): void
    {
        $place = $this->resolve('203.0.113.9', ['cf-ipcity' => 'Manila', 'cf-ipcountry' => 'PH']);

        $this->assertTrue($place['campus']);
        $this->assertSame('campus', $place['place_key']);
        $this->assertSame(config('watchtower.campus.label'), $place['place_label']);
        $this->assertSame(config('watchtower.campus.lat'), $place['lat']);
        $this->assertSame(config('watchtower.campus.lon'), $place['lon']);
    }

    public function test_forged_x_forwarded_for_or_cf_connecting_ip_does_not_grant_campus(): void
    {
        $place = $this->resolve('198.51.100.7', ['x-forwarded-for' => '203.0.113.9', 'cf-connecting-ip' => '203.0.113.9']);

        $this->assertFalse($place['campus']);
    }

    public function test_city_from_headers_is_rounded(): void
    {
        $place = $this->resolve('198.51.100.7', $this->butuan());

        $this->assertSame('ph:caraga:butuan', $place['place_key']);
        $this->assertSame('Butuan, Caraga', $place['place_label']);
        $this->assertSame(8.9, $place['lat']);
        $this->assertSame(125.5, $place['lon']);
    }

    public function test_ph_without_a_city_is_a_region_or_country_place_not_unavailable(): void
    {
        $region = $this->resolve('198.51.100.7', ['cf-ipcountry' => 'PH', 'cf-region' => 'Caraga']);
        $this->assertSame('ph:caraga', $region['place_key']);
        $this->assertSame('Caraga', $region['place_label']);
        $this->assertNull($region['lat']);

        $country = $this->resolve('198.51.100.7', ['cf-ipcountry' => 'PH']);
        $this->assertSame('ph', $country['place_key']);
        $this->assertSame('Philippines', $country['place_label']);
        $this->assertSame('PH', $country['country']);
    }

    public function test_outside_ph_and_unknown_countries(): void
    {
        $this->assertSame('intl:SG', $this->resolve('198.51.100.7', ['cf-ipcountry' => 'SG'])['place_key']);

        foreach ([['cf-ipcountry' => 'XX'], ['cf-ipcountry' => 'T1'], []] as $headers) {
            $place = $this->resolve('198.51.100.7', $headers);
            $this->assertSame('unknown', $place['place_key']);
            $this->assertSame('Location unavailable', $place['place_label']);
            $this->assertNull($place['lat']);
        }
    }

    public function test_accented_and_latin1_city_names_stay_valid_utf8(): void
    {
        foreach (["Para\u{00F1}aque", "Para\xF1aque"] as $city) {
            $place = $this->resolve('198.51.100.7', $this->butuan(['cf-ipcity' => $city, 'cf-region' => 'Metro Manila']));

            $this->assertNotFalse(json_encode($place));
            $this->assertStringContainsString("Para\u{00F1}aque", $place['place_label']);
        }
    }

    public function test_ipv6_client_falls_back_to_headers(): void
    {
        $this->assertSame('ph:caraga:butuan', $this->resolve('2001:db8::1', $this->butuan())['place_key']);
    }

    public function test_garbage_coordinates_are_null(): void
    {
        foreach ([['abc', '125.5'], ['8.9', '999'], ['', '']] as [$lat, $lon]) {
            $place = $this->resolve('198.51.100.7', $this->butuan(['cf-iplatitude' => $lat, 'cf-iplongitude' => $lon]));

            $this->assertNull($place['lat']);
            $this->assertNull($place['lon']);
        }
    }
}
