<?php

namespace App\Services\Atlas\LiveAccess;

use App\Models\HR\OnlinePunchGeofenceZone;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What the Live Access tab shows right now. The privacy rules live here, on the server:
 * names and photos only with $withPeople, students and parents never individually,
 * and a place with fewer than MIN_GROUP of them is folded into "Other places".
 */
class LiveAccessSnapshot
{
    public const MIN_GROUP = 5;

    private const ACTIVE_SECONDS = 300;

    private const FEED_LIMIT = 30;

    /** A geofence zone this close to the configured campus point (degrees, about 20 km) is the campus. */
    private const CAMPUS_WITHIN = 0.18;

    public function __construct(private readonly PresenceStore $store) {}

    public function build(bool $withPeople): array
    {
        try {
            $entries = $this->store->since(now()->timestamp - PresenceStore::TTL);
        } catch (\Throwable) {
            // Unknown is not zero: the page must say it cannot see, not that nobody is on.
            return ['available' => false, 'refreshed_at' => now()->toISOString(), 'counts' => null];
        }

        [$entries, $users] = $this->withLiveAccounts(collect(array_values($entries)));
        $activeFrom = now()->timestamp - self::ACTIVE_SECONDS;

        // One row per person, device and place: a new session id (sign-in, two-step check) is not a new device.
        $rows = $entries->sortByDesc('at')
            ->unique(fn (array $e) => implode('|', [$e['subject'], $e['device'], $e['os'], $e['browser'], $e['place_key']]))
            ->values()
            ->map(fn (array $e) => $e + ['active' => $e['at'] >= $activeFrom]);

        $plotted = $rows->filter(fn (array $e) => $e['campus'] || ($e['country'] === 'PH' && $e['lat'] !== null));
        $other = ['students' => 0, 'parents' => 0];
        $places = [];

        foreach ($plotted->groupBy('place_key') as $key => $at) {
            $staff = $at->where('audience', 'staff');
            $students = $at->where('audience', 'student')->unique('subject')->count();
            $parents = $at->where('audience', 'parent')->unique('subject')->count();
            $shown = $at;

            if ($students + $parents < self::MIN_GROUP) {
                $other['students'] += $students;
                $other['parents'] += $parents;
                $students = $parents = 0;
                $shown = $staff;
            }
            if ($shown->isEmpty()) {
                continue;
            }

            $first = $shown->first();
            $places[] = [
                'key' => $key,
                'label' => $first['place_label'],
                'campus' => (bool) $first['campus'],
                'approximate' => ! $first['campus'],
                'lat' => $first['lat'],
                'lon' => $first['lon'],
                'staff' => $staff->unique('subject')->count(),
                'students' => $students,
                'parents' => $parents,
                'devices' => $this->tally($shown, 'device'),
                'modules' => $this->tally($shown, 'module_name'),
                'people' => $withPeople ? $this->people($staff, $users) : [],
            ];
        }

        // Before the return below: this adds small overseas groups to $other.
        $outside = $this->outside($rows, $other);
        $online = $rows->where('active', true)->unique('subject')->count();
        $campus = $rows->where('active', true)->where('campus', true)->unique('subject')->count();

        return [
            'available' => true,
            'refreshed_at' => now()->toISOString(),
            'counts' => [
                'online' => $online,
                'campus' => $campus,
                'elsewhere' => $online - $campus,
                'devices' => $rows->where('active', true)->count(),
                'places' => count($places),
            ],
            'campus' => $this->campusPoint(),
            'places' => collect($places)->sortByDesc(fn (array $p) => $p['staff'] + $p['students'] + $p['parents'])->values()->all(),
            'other' => $other,
            'outside_ph' => $outside,
            'unknown' => $rows->reject(fn (array $e) => $e['campus'] || ($e['country'] === 'PH' && $e['lat'] !== null) || ($e['country'] !== null && $e['country'] !== 'PH'))->unique('subject')->count(),
            'breakdown' => [
                'devices' => $this->tally($rows, 'device'),
                'os' => $this->tally($rows, 'os'),
                'browsers' => $this->tally($rows, 'browser'),
                'modules' => $this->tally($rows, 'module_name'),
            ],
            'feed' => $withPeople ? $this->feed($rows, $users) : [],
        ];
    }

    /**
     * Where the map draws the campus. The configured point is rounded to about a city, which is kilometres
     * off once streets are visible; the geofence used for online punching is the campus itself.
     *
     * @return array{lat: float, lon: float}
     */
    private function campusPoint(): array
    {
        $at = config('watchtower.campus');
        $distance = fn (OnlinePunchGeofenceZone $z) => hypot($z->latitude - $at['lat'], $z->longitude - $at['lon']);
        $zone = OnlinePunchGeofenceZone::where('is_active', true)->get()
            ->filter(fn (OnlinePunchGeofenceZone $z) => $distance($z) <= self::CAMPUS_WITHIN)
            ->sortBy($distance)->first();

        return $zone
            ? ['lat' => round((float) $zone->latitude, 5), 'lon' => round((float) $zone->longitude, 5)]
            : ['lat' => (float) $at['lat'], 'lon' => (float) $at['lon']];
    }

    /** Drop entries of accounts that are gone, inactive or suspended. @return array{Collection, Collection} */
    private function withLiveAccounts(Collection $entries): array
    {
        $id = fn (array $e) => str_starts_with($e['subject'], 'u:') ? (int) substr($e['subject'], 2) : null;

        $users = User::whereIn('id', $entries->map($id)->filter()->unique()->values())
            ->where('status', '<>', 'inactive')
            ->get(['id', 'name', 'profile_picture', 'suspended_at', 'suspended_until'])
            ->reject(fn (User $u) => $u->isSuspended())
            ->keyBy('id');

        return [$entries->filter(fn (array $e) => $id($e) === null || $users->has($id($e)))->values(), $users];
    }

    /** Distinct people per value of $field, largest first. */
    private function tally(Collection $rows, string $field): array
    {
        return $rows->filter(fn (array $e) => ! empty($e[$field]))
            ->groupBy($field)
            ->map(fn (Collection $g) => $g->unique('subject')->count())
            ->sortDesc()
            ->all();
    }

    private function people(Collection $staff, Collection $users): array
    {
        return $staff->groupBy('user_id')->map(function (Collection $rows, $userId) use ($users) {
            $user = $users->get((int) $userId);

            return $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'initials' => $this->initials($user->name),
                'photo' => $user->profile_picture,
                'state' => $rows->contains('active', true) ? 'active' : 'idle',
                'devices' => $rows->map(fn (array $e) => [
                    'device' => $e['device'], 'os' => $e['os'], 'browser' => $e['browser'],
                    'module' => $e['module_name'], 'last_activity' => $e['at'],
                ])->values()->all(),
            ] : null;
        })
            ->filter()
            ->sortBy([['state', 'asc'], fn (array $a, array $b) => $b['devices'][0]['last_activity'] <=> $a['devices'][0]['last_activity']])
            ->values()
            ->all();
    }

    private function feed(Collection $rows, Collection $users): array
    {
        return $rows->where('audience', 'staff')
            ->filter(fn (array $e) => $users->has((int) $e['user_id']))
            ->take(self::FEED_LIMIT)
            ->map(fn (array $e) => [
                'id' => (int) $e['user_id'],
                'name' => $users->get((int) $e['user_id'])->name,
                'device' => $e['device'],
                'place' => $e['place_label'],
                'place_key' => $e['place_key'],
                'module' => $e['module_name'],
                'at' => $e['at'],
            ])->values()->all();
    }

    /** Countries other than the Philippines, as a list. Small student/parent groups join "other" here too. */
    private function outside(Collection $rows, array &$other): array
    {
        $out = [];
        foreach ($rows->filter(fn (array $e) => ! $e['campus'] && $e['country'] !== null && $e['country'] !== 'PH')->groupBy('country') as $country => $at) {
            $count = $at->where('audience', 'staff')->unique('subject')->count();
            $students = $at->where('audience', 'student')->unique('subject')->count();
            $parents = $at->where('audience', 'parent')->unique('subject')->count();

            if ($students + $parents < self::MIN_GROUP) {
                $other['students'] += $students;
                $other['parents'] += $parents;
            } else {
                $count += $students + $parents;
            }
            if ($count > 0) {
                $out[] = ['country' => $country, 'count' => $count];
            }
        }

        return collect($out)->sortByDesc('count')->values()->all();
    }

    private function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = count($words) > 1 ? [$words[0], end($words)] : $words;

        return mb_strtoupper(implode('', array_map(fn (string $w) => mb_substr($w, 0, 1), $letters)));
    }
}
