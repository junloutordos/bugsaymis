<?php

namespace App\Services\Monitoring;

use App\Models\ErrorOccurrence;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What has gone wrong since the last check and is worth telling MIS about: a server error not seen in the past
 * 30 days, a known one that keeps happening, or a failed background job. Reads what the app already records.
 * Exception messages are left out on purpose: they can carry personal data.
 */
class ProductionAlertService
{
    /** A known error alerts only once it happens this often between two checks. */
    public const REPEAT_THRESHOLD = 5;

    public const NEW_AFTER_DAYS = 30;

    /** The same problem is not mentioned again for this long. */
    public const QUIET_HOURS = 24;

    private const LAST_CHECK = 'alerts:last-check';

    /** @return array{errors: list<array>, jobs: list<array>, keys: list<string>} */
    public function collect(): array
    {
        // Picks up where the last alert check ended, never more than a day back.
        $since = Cache::get(self::LAST_CHECK) ?? now()->subMinutes(10);
        $since = $since->max(now()->subDay());
        $keys = [];

        return ['errors' => $this->errors($since, $keys), 'jobs' => $this->failedJobs($since, $keys), 'keys' => $keys];
    }

    /** Call once the alert has been sent (or there was nothing to send). */
    public function markChecked(array $keys): void
    {
        foreach ($keys as $key) {
            Cache::put($key, true, now()->addHours(self::QUIET_HOURS));
        }
        Cache::put(self::LAST_CHECK, now(), now()->addDays(2));
    }

    private function errors(CarbonInterface $since, array &$keys): array
    {
        $out = [];
        foreach (ErrorOccurrence::where('created_at', '>', $since)->orderByDesc('created_at')->get()->groupBy('fingerprint') as $fingerprint => $rows) {
            $key = "alerts:error:{$fingerprint}";
            $new = ! ErrorOccurrence::where('fingerprint', $fingerprint)
                ->whereBetween('created_at', [now()->subDays(self::NEW_AFTER_DAYS), $since])->exists();

            if (Cache::has($key) || (! $new && $rows->count() < self::REPEAT_THRESHOLD)) {
                continue;
            }

            $latest = $rows->first();
            $frame = $latest->frames[0] ?? null;
            $keys[] = $key;
            $out[] = [
                'class' => $latest->exception_class,
                'page' => $latest->route_name ?? $latest->url_path,
                'where' => $frame ? "{$frame['file']}:{$frame['line']}" : null,
                'reference' => $latest->reference,
                'count' => $rows->count(),
                'users' => $rows->pluck('user_id')->filter()->unique()->count(),
                'new' => $new,
            ];
        }

        return $out;
    }

    private function failedJobs(CarbonInterface $since, array &$keys): array
    {
        $out = [];
        $rows = DB::table('failed_jobs')->where('failed_at', '>', $since)->orderByDesc('failed_at')->get(['payload', 'exception', 'failed_at']);

        foreach ($rows->groupBy(fn ($r) => class_basename(json_decode($r->payload, true)['displayName'] ?? 'Unknown job')) as $job => $group) {
            $key = "alerts:job:{$job}";
            if (Cache::has($key)) {
                continue;
            }
            $keys[] = $key;
            $out[] = [
                'job' => $job,
                'count' => $group->count(),
                // The exception's type only: its message can carry personal data, and this goes out by email.
                'class' => strtok((string) $group->first()->exception, ":\n") ?: 'Unknown',
            ];
        }

        return $out;
    }
}
