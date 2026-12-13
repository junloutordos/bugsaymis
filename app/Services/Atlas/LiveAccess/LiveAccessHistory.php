<?php

namespace App\Services\Atlas\LiveAccess;

use App\Models\Atlas\AtlasPresenceHourly;
use Illuminate\Support\Facades\DB;

class LiveAccessHistory
{
    /** A person counts as present if active within this many seconds (the "active" state on the map). */
    private const ACTIVE_SECONDS = 300;

    public function __construct(private readonly PresenceStore $store) {}

    /** Hours with saved counts, oldest first, under the same small-group rule as the live map. */
    public function read(string $range): array
    {
        $from = now()->startOfHour()->subHours($range === '7d' ? 167 : 23);
        $rows = AtlasPresenceHourly::where('device', 'all')->where('os', 'all')
            ->where('hour_bucket', '>=', $from)->orderBy('hour_bucket')->get();

        $peak = null;
        $top = null;
        $hours = [];

        foreach ($rows->groupBy(fn (AtlasPresenceHourly $r) => $r->hour_bucket->toIso8601String()) as $at => $inHour) {
            $other = ['students' => 0, 'parents' => 0];
            $places = [];
            $people = 0;

            foreach ($inHour->groupBy('place_key') as $key => $here) {
                $count = fn (string $audience) => (int) $here->where('audience', $audience)->sum('peak_people');
                [$staff, $students, $parents] = [$count('staff'), $count('student'), $count('parent')];
                $people += $staff + $students + $parents;

                if ($students + $parents < LiveAccessSnapshot::MIN_GROUP) {
                    $other['students'] += $students;
                    $other['parents'] += $parents;
                    $students = $parents = 0;
                }

                $first = $here->first();
                // Only places the map can draw; unknown and overseas rows still count towards the hour.
                if ($staff + $students + $parents === 0 || $first->lat === null) {
                    continue;
                }
                $places[] = [
                    'key' => $key, 'label' => $first->place_label, 'campus' => $first->campus,
                    'lat' => $first->lat, 'lon' => $first->lon,
                    'staff' => $staff, 'students' => $students, 'parents' => $parents,
                ];

                $total = $staff + $students + $parents;
                if (! $first->campus && $total > ($top['people'] ?? 0)) {
                    $top = ['label' => $first->place_label, 'people' => $total];
                }
            }

            if ($people > ($peak['people'] ?? 0)) {
                $peak = ['at' => $at, 'people' => $people];
            }
            // 'people' is the same total "Busiest" compares, including those with no place to draw.
            $hours[] = ['at' => $at, 'people' => $people, 'places' => $places, 'other' => $other];
        }

        return ['range' => $range, 'hours' => $hours, 'insights' => ['peak_hour' => $peak, 'top_place' => $top]];
    }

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

        $this->trim();

        return count($groups);
    }

    public function trim(): void
    {
        AtlasPresenceHourly::where('hour_bucket', '<', now()->subMonths(13))->delete();
    }
}
