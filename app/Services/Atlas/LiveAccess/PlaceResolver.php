<?php

namespace App\Services\Atlas\LiveAccess;

use App\Services\HR\NetworkTrustService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Where a request comes from, coarsely: the campus network, or the city Cloudflare reports.
 * Campus is decided from REMOTE_ADDR only (nginx has already put the real client IP there);
 * headers a client can write never grant it. Coordinates are kept to one decimal (~11 km).
 */
class PlaceResolver
{
    public function __construct(private readonly NetworkTrustService $network) {}

    /** @return array{place_key:string, place_label:string, country:?string, lat:?float, lon:?float, campus:bool} */
    public function resolve(Request $request): array
    {
        if ($this->onCampus($request->server('REMOTE_ADDR'))) {
            $campus = config('watchtower.campus');

            return $this->place('campus', $campus['label'], 'PH', $campus['lat'], $campus['lon'], true);
        }

        $country = strtoupper($this->header($request, 'cf-ipcountry'));
        // XX = unknown, T1 = Tor: neither is a place.
        if (! preg_match('/^[A-Z]{2}$/', $country) || $country === 'XX') {
            return $this->place('unknown', 'Location unavailable', null, null, null);
        }

        if ($country !== 'PH') {
            return $this->place('intl:'.$country, $country, $country, null, null);
        }

        $city = $this->header($request, 'cf-ipcity');
        $region = $this->header($request, 'cf-region');
        if ($city === '') {
            // Cloudflare often has no city for mobile-carrier addresses: the region, or at least the country, is still a place.
            return $region === ''
                ? $this->place('ph', 'Philippines', $country, null, null)
                : $this->place('ph:'.Str::slug($region), $region, $country, null, null);
        }

        $lat = $this->coordinate($request->headers->get('cf-iplatitude'), 90);
        $lon = $this->coordinate($request->headers->get('cf-iplongitude'), 180);
        if ($lat === null || $lon === null) {
            $lat = $lon = null;
        }

        return $this->place(
            'ph:'.Str::slug($region).':'.Str::slug($city),
            $region === '' ? $city : "{$city}, {$region}",
            $country, $lat, $lon,
        );
    }

    private function onCampus(?string $ip): bool
    {
        if (! $ip) {
            return false;
        }

        return (bool) Cache::remember('watchtower.campus_ip.'.sha1($ip), 60, fn () => $this->network->resolve($ip)['status'] === 'trusted');
    }

    private function header(Request $request, string $name): string
    {
        $value = trim((string) $request->headers->get($name, ''));
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }

        return Str::limit($value, 60, '');
    }

    private function coordinate(?string $value, int $limit): ?float
    {
        if ($value === null || ! is_numeric($value) || abs((float) $value) > $limit) {
            return null;
        }

        return round((float) $value, 1);
    }

    private function place(string $key, string $label, ?string $country, ?float $lat, ?float $lon, bool $campus = false): array
    {
        return ['place_key' => $key, 'place_label' => $label, 'country' => $country, 'lat' => $lat, 'lon' => $lon, 'campus' => $campus];
    }
}
