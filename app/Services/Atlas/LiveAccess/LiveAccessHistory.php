<?php

namespace App\Services\Atlas\LiveAccess;

use App\Models\Atlas\AtlasPresenceHourly;
use Illuminate\Support\Facades\DB;

class LiveAccessHistory
{
    /** A person counts as present if active within this many seconds (the "active" state on the map). */
    private const ACTIVE_SECONDS = 300;

    public function __construct(private readonly PresenceStore $store) {}

    /** Record the current moment into this hour's peaks. Returns the number of rows touched. */
    public function capture(): int
    {
        $groups = [];
        foreach ($this->store->since(now()->timestamp - self::ACTIVE_SECONDS) as $entry) {
            // One "all" group for distinct people, one per device and OS for the breakdown.
            foreach ([['all', 'all'], [$entry['device'] ?? 'unknown', $entry['os'] ?? 'Unknown']] as [$device, $os]) {
                $key = implode('|', [$entry['place_key'], $entry['audience'], $device, $os]);
                $groups[$key] ??= ['entry' => $entry, 'audience' => $entry['audience'], 'device' => $device, 'os' => $os, 'sessions' => 0, 'people' => []];
                $groups[$key]['sessions']++;
                $groups[$key]['people'][$entry['subject']] = true;
            }
        }

        $hour = now()->startOfHour()->toDateTimeString();
        foreach ($groups as $g) {
            DB::statement('
                INSERT INTO atlas_presence_hourly
                    (hour_bucket, place_key, place_label, lat, lon, campus, audience, device, os, peak_sessions, peak_people)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    peak_sessions = GREATEST(peak_sessions, VALUES(peak_sessions)),
                    peak_people   = GREATEST(peak_people, VALUES(peak_people))
            ', [
                $hour, mb_substr($g['entry']['place_key'], 0, 120), mb_substr($g['entry']['place_label'], 0, 130),
                $g['entry']['lat'] ?? null, $g['entry']['lon'] ?? null, (int) ($g['entry']['campus'] ?? false),
                $g['audience'], $g['device'], $g['os'], $g['sessions'], count($g['people']),
            ]);
        }

        AtlasPresenceHourly::where('hour_bucket', '<', now()->subMonths(13))->delete();

        return count($groups);
    }
}
