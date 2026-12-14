<?php

namespace App\Services\Atlas\Threats;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\HR\NetworkTrustService;
use Illuminate\Support\Collection;

/**
 * What was refused or flagged: web server refusals and sign-in failures of the last hour, GuardDuty findings
 * of the last week. These are signals, not proof of an attack, and the campus network (many people behind
 * one address) never counts as more than something to watch.
 */
class ThreatBoard
{
    private const FEED_LIMIT = 40;

    private const BUCKET_SECONDS = 300;

    /** Paths nobody using Atlas asks for; scanners do. */
    private const PROBE = '#(^/\.(env|git|aws|htaccess|htpasswd)|wp-(login|admin|content|includes)|xmlrpc|phpunit|phpmyadmin|/cgi-bin|/actuator|\.(aspx?|jsp|cgi|sql|bak)$)#i';

    private const SIGNINS = [
        'mfa.challenge_failed' => 'code_failed',
        'mfa.lockout' => 'lockout',
        'mfa.passkey_failed' => 'passkey_failed',
    ];

    public function __construct(
        private readonly AccessLogSignals $log,
        private readonly AwsFindings $aws,
        private readonly NetworkTrustService $network,
    ) {}

    public function read(): array
    {
        $lines = $this->log->lines();
        $raw = $this->aws->raw();

        $requests = $this->requests($lines ?? []);
        $signins = $this->signins();
        $findings = $this->findings($raw ?? []);
        $events = $this->group($requests->concat($signins));
        $sources = ['logs' => $lines !== null, 'signins' => true, 'aws' => $raw !== null];

        return [
            'level' => $this->level($events, $findings, $sources),
            'sources' => $sources,
            'refreshed_at' => now()->toISOString(),
            'totals' => [
                'requests' => $requests->count(),
                'signins' => $signins->count(),
                'addresses' => $events->pluck('ip')->filter()->unique()->count(),
                'findings' => count($findings),
            ],
            'events' => $events->take(self::FEED_LIMIT)->values()->all(),
            'countries' => $events->where('campus', false)->whereNotNull('country')->groupBy('country')
                ->map(fn (Collection $g, string $country) => [
                    'country' => $country,
                    'count' => $g->sum('count'),
                    'severity' => $this->worst($g->pluck('severity')),
                ])->sortByDesc('count')->values()->all(),
            'timeline' => $this->timeline($requests->concat($signins)),
            'findings' => $findings,
        ];
    }

    private function requests(array $lines): Collection
    {
        $pattern = '#^(\S+) \S+ \S+ \[([^\]]+)\] "[A-Z]+ (\S+)[^"]*" (\d{3}) .*?(?:cc="([A-Z]{2})?[^"]*")?\s*$#';
        $from = now()->timestamp - AccessLogSignals::WINDOW_SECONDS;
        $out = [];

        foreach ($lines as $line) {
            if (! preg_match($pattern, trim($line), $m)) {
                continue;
            }
            $at = \DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[2])?->getTimestamp();
            $path = mb_substr(explode('?', $m[3])[0], 0, 80); // never the query string: it can carry tokens
            $status = (int) $m[4];
            $type = match (true) {
                $status === 429 => 'rate_limited',
                $status >= 400 && preg_match(self::PROBE, $path) === 1 => 'probe',
                $status === 403 => 'refused',
                default => null,
            };
            if ($type === null || $at === null || $at < $from) {
                continue;
            }
            $country = $m[5] ?? '';
            $out[] = ['type' => $type, 'ip' => $m[1], 'at' => $at, 'path' => $path, 'who' => null,
                'country' => in_array($country, ['', 'XX', 'T1'], true) ? null : $country];
        }

        return collect($out);
    }

    private function signins(): Collection
    {
        $rows = AuditLog::whereIn('action', array_keys(self::SIGNINS))
            ->where('created_at', '>=', now()->subSeconds(AccessLogSignals::WINDOW_SECONDS))
            ->latest('id')->limit(500)->get(['user_id', 'action', 'ip_address', 'created_at']);
        $names = User::whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        return $rows->toBase()->map(fn (AuditLog $r) => [
            'type' => self::SIGNINS[$r->action], 'ip' => $r->ip_address, 'at' => $r->created_at->timestamp,
            'path' => null, 'who' => $names[$r->user_id] ?? null, 'country' => null,
        ]);
    }

    /** One line per kind of thing from one address, worst first. */
    private function group(Collection $items): Collection
    {
        $campus = [];
        $onCampus = fn (?string $ip) => $ip !== null
            && ($campus[$ip] ??= $this->network->resolve($ip)['status'] === 'trusted');
        $rank = ['danger' => 0, 'warn' => 1, 'info' => 2];

        return $items->groupBy(fn (array $e) => "{$e['type']}|{$e['ip']}|{$e['who']}")
            ->map(function (Collection $g) use ($onCampus) {
                $last = $g->sortByDesc('at')->first();
                $home = (bool) $onCampus($last['ip']);

                return [
                    'type' => $last['type'], 'ip' => $last['ip'], 'who' => $last['who'], 'path' => $last['path'],
                    'campus' => $home,
                    'country' => $home ? null : $g->pluck('country')->filter()->first(),
                    'count' => $g->count(),
                    'at' => $last['at'],
                    'severity' => $this->severity($last['type'], $g->count(), $home),
                ];
            })
            ->sortBy(fn (array $e) => [$rank[$e['severity']], -$e['at']])
            ->values();
    }

    private function severity(string $type, int $count, bool $campus): string
    {
        [$warn, $danger] = match ($type) {
            'probe' => [1, 20],
            'rate_limited' => [10, 100],
            'refused' => [30, 100],
            'lockout' => [1, PHP_INT_MAX],
            default => [5, PHP_INT_MAX], // wrong codes and passkeys are mostly people mistyping
        };

        return match (true) {
            $count >= $danger && ! $campus => 'danger',
            $count >= $warn => 'warn',
            default => 'info',
        };
    }

    private function findings(array $raw): array
    {
        return collect($raw)
            ->reject(function (array $f) {
                $extra = json_decode($f['Service']['AdditionalInfo']['Value'] ?? '', true);

                return ($extra['sample'] ?? false) || ($f['Service']['Archived'] ?? false) || $f['Severity'] < 4;
            })
            ->sortByDesc('Severity')
            ->map(fn (array $f) => [
                'title' => $f['Title'], 'type' => $f['Type'], 'count' => $f['Service']['Count'] ?? 1,
                'severity' => $f['Severity'] >= 7 ? 'danger' : 'warn',
                'at' => strtotime($f['UpdatedAt']) ?: null,
            ])
            ->values()->all();
    }

    private function level(Collection $events, array $findings, array $sources): string
    {
        $worst = $this->worst($events->pluck('severity')->concat(array_column($findings, 'severity')));

        return match (true) {
            $worst === 'danger' => 'alert',
            $worst === 'warn' => 'watch',
            in_array(false, $sources, true) => 'unknown',
            default => 'quiet',
        };
    }

    private function worst(Collection $severities): string
    {
        return $severities->contains('danger') ? 'danger' : ($severities->contains('warn') ? 'warn' : 'info');
    }

    /** Signals per 5 minutes over the last hour, oldest first. */
    private function timeline(Collection $items): array
    {
        $size = intdiv(AccessLogSignals::WINDOW_SECONDS, self::BUCKET_SECONDS);
        $buckets = array_fill(0, $size, 0);
        foreach ($items as $item) {
            $ago = intdiv(max(0, now()->timestamp - $item['at']), self::BUCKET_SECONDS);
            if ($ago < $size) {
                $buckets[$size - 1 - $ago]++;
            }
        }

        return $buckets;
    }
}
