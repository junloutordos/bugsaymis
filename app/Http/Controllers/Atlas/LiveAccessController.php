<?php

namespace App\Http\Controllers\Atlas;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Atlas\LiveAccess\CloudFlow;
use App\Services\Atlas\LiveAccess\LiveAccessHistory;
use App\Services\Atlas\LiveAccess\LiveAccessSnapshot;
use App\Services\Atlas\Threats\ThreatBoard;
use App\Services\Atlas\WatchTowerAccess;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** JSON behind the WatchTower Live Access tab. Route middleware already requires atlas.watchtower.view. */
class LiveAccessController extends Controller
{
    public function show(Request $request, LiveAccessSnapshot $snapshot)
    {
        $this->ensureAvailable();
        $withPeople = WatchTowerAccess::canViewUsage($request->user());
        $this->auditOncePerHour($request->user());

        return response()->json(Cache::remember(
            'atlas.live_access.'.($withPeople ? 'people' : 'counts'), 10,
            fn () => $snapshot->build($withPeople),
        ));
    }

    public function history(Request $request, LiveAccessHistory $history)
    {
        $this->ensureAvailable();
        $range = $request->validate(['range' => ['sometimes', 'in:24h,7d']])['range'] ?? '24h';

        return response()->json(Cache::remember("atlas.live_access.history.{$range}", 60, fn () => $history->read($range)));
    }

    public function flow(CloudFlow $flow)
    {
        $this->ensureAvailable();

        return response()->json($flow->read());
    }

    public function threats(Request $request, ThreatBoard $board)
    {
        $this->ensureAvailable();
        abort_unless(WatchTowerAccess::canViewSecurity($request->user()), 403);
        $this->auditOncePerHour($request->user(), 'security');

        return response()->json(Cache::remember('atlas.live_access.threats', 30, fn () => $board->read()));
    }

    /** The tab lives in the command center, so its data is only served while both switches are on. */
    private function ensureAvailable(): void
    {
        abort_unless(WatchTowerAccess::liveAccessEnabled() && WatchTowerAccess::commandCenterEnabled(), 404);
    }

    private function auditOncePerHour(User $user, string $what = 'live_access'): void
    {
        if (Cache::add("atlas.watchtower.audit.{$what}.{$user->id}", 1, 3600)) {
            AuditLogger::log(['action' => "watchtower.{$what}.viewed", 'auditable_type' => User::class, 'auditable_id' => $user->id]);
        }
    }
}
