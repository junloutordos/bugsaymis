<?php

namespace App\Services\Atlas;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** Gate helpers for the WatchTower command center (flag, cost/usage permissions, budget). */
final class WatchTowerAccess
{
    public const FLAG_KEY = 'watchtower.command_center';

    public const BUDGET_KEY = 'watchtower.monthly_budget_usd';

    public const LIVE_COLLECT_KEY = 'watchtower.live_access_collect';

    public const LIVE_TAB_KEY = 'watchtower.live_access';

    /** Cached: asked on every recorded request. */
    public static function liveAccessCollecting(): bool
    {
        return (bool) Cache::remember(self::LIVE_COLLECT_KEY, 60, fn () => (bool) SystemSetting::find(self::LIVE_COLLECT_KEY)?->value);
    }

    public static function liveAccessEnabled(): bool
    {
        return (bool) SystemSetting::find(self::LIVE_TAB_KEY)?->value;
    }

    public static function commandCenterEnabled(): bool
    {
        return (bool) SystemSetting::find(self::FLAG_KEY)?->value;
    }

    public static function canViewCost(User $user): bool
    {
        return $user->hasPermission('atlas.watchtower.cost');
    }

    public static function canViewUsage(User $user): bool
    {
        return $user->hasPermission('atlas.watchtower.usage');
    }

    public static function canViewSecurity(User $user): bool
    {
        return $user->hasPermission('atlas.watchtower.security');
    }

    public static function budgetUsd(): ?float
    {
        $value = SystemSetting::find(self::BUDGET_KEY)?->value;

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
