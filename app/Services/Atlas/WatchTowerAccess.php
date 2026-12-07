<?php

namespace App\Services\Atlas;

use App\Models\SystemSetting;
use App\Models\User;

/** Gate helpers for the WatchTower command center (flag, cost/usage permissions, budget). */
final class WatchTowerAccess
{
    public const FLAG_KEY = 'watchtower.command_center';

    public const BUDGET_KEY = 'watchtower.monthly_budget_usd';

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

    public static function budgetUsd(): ?float
    {
        $value = SystemSetting::find(self::BUDGET_KEY)?->value;

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }
}
