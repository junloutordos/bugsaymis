<?php

namespace App\Services\Status;

use App\Models\Status\Incident;
use App\Models\Status\Maintenance;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Publishes incidents.json to the independent status bucket (disk "status") and invalidates its CDN copy.
 * Never throws: an admin posting an incident must not get a 500 because publishing failed — it is logged instead.
 */
class StatusPublisher
{
    private const RESOLVED_WINDOW_DAYS = 90;

    /** @param Closure(string): void|null $invalidate Test seam; defaults to a CloudFront invalidation. */
    public function __construct(private ?Closure $invalidate = null)
    {
    }

    public function publish(): void
    {
        try {
            $ok = Storage::disk('status')->put(
                'incidents.json',
                json_encode($this->document(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ['ContentType' => 'application/json', 'CacheControl' => 'max-age=30'],
            );
            if ($ok === false) {
                Log::error('Status page: writing incidents.json failed.');

                return;
            }
            $this->invalidate('/incidents.json');
        } catch (\Throwable $e) {
            Log::error('Status page: publishing incidents.json failed.', ['exception' => $e->getMessage()]);
        }
    }

    /** The document exactly as the public page reads it (see the plan's JSON contract). */
    public function document(): array
    {
        $incidents = Incident::with(['components:id,slug', 'updates'])
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', now()->subDays(self::RESOLVED_WINDOW_DAYS)))
            ->orderByDesc('started_at')->get();

        $maintenances = Maintenance::with('components:id,slug')
            ->where('ends_at', '>=', now()->subDay())->orderBy('starts_at')->get();

        return [
            'generatedAt' => now()->utc()->toIso8601ZuluString(),
            'incidents' => $incidents->map(fn (Incident $i) => [
                'id' => (string) $i->id,
                'title' => $i->title,
                'status' => $i->status,
                'impact' => $i->impact,
                'componentIds' => $i->components->pluck('slug')->values()->all(),
                'startedAt' => $i->started_at->utc()->toIso8601ZuluString(),
                'resolvedAt' => $i->resolved_at?->utc()->toIso8601ZuluString(),
                'auto' => (bool) $i->auto,
                'updates' => $i->updates->map(fn ($u) => [
                    'status' => $u->status,
                    'body' => $u->body,
                    'at' => $u->created_at->utc()->toIso8601ZuluString(),
                ])->values()->all(),
            ])->values()->all(),
            'maintenances' => $maintenances->map(fn (Maintenance $m) => [
                'id' => (string) $m->id,
                'title' => $m->title,
                'body' => $m->body ?? '',
                'componentIds' => $m->components->pluck('slug')->values()->all(),
                'startsAt' => $m->starts_at->utc()->toIso8601ZuluString(),
                'endsAt' => $m->ends_at->utc()->toIso8601ZuluString(),
                'status' => $m->state(),
            ])->values()->all(),
        ];
    }

    private function invalidate(string $path): void
    {
        $distribution = config('services.status.distribution_id');
        if (! $distribution) {
            return;
        }

        if ($this->invalidate) {
            ($this->invalidate)($path);

            return;
        }

        // Invalidation is best effort: the file still expires from the CDN on its own within 30 seconds.
        (new \Aws\CloudFront\CloudFrontClient(['region' => 'us-east-1', 'version' => 'latest']))->createInvalidation([
            'DistributionId' => $distribution,
            'InvalidationBatch' => [
                'CallerReference' => 'status-'.microtime(true),
                'Paths' => ['Quantity' => 1, 'Items' => [$path]],
            ],
        ]);
    }
}
