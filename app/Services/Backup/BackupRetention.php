<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Google\Service\Drive\DriveFile;

/**
 * Which Drive backups are past their keeping period: everything is kept for a few days,
 * then the last copy of each day, then the last copy of each month. The newest backup
 * is never expired, however old.
 */
class BackupRetention
{
    /**
     * @param  DriveFile[]  $files
     * @return DriveFile[]  oldest first
     */
    public function expired(array $files, CarbonImmutable $now): array
    {
        $timezone = config('app.timezone');
        $now = $now->setTimezone($timezone);
        $everyCopySince = $now->subDays((int) config('backup.retention.all_days', 7));
        $dailySince = $now->subDays((int) config('backup.retention.daily_days', 30));
        $monthlySince = $now->startOfMonth()->subMonthsNoOverflow((int) config('backup.retention.monthly_months', 12) - 1);

        $dated = array_map(fn (DriveFile $f) => ['file' => $f, 'at' => CarbonImmutable::parse($f->getCreatedTime())->setTimezone($timezone)], $files);
        usort($dated, fn ($a, $b) => $b['at'] <=> $a['at']); // newest first, so the first seen of a day or month is its last copy

        $expired = [];
        $days = [];
        $months = [];
        foreach ($dated as $i => ['file' => $file, 'at' => $at]) {
            $lastOfDay = ! isset($days[$at->format('Y-m-d')]);
            $lastOfMonth = ! isset($months[$at->format('Y-m')]);
            $days[$at->format('Y-m-d')] = $months[$at->format('Y-m')] = true;

            $keep = $i === 0
                || $at >= $everyCopySince
                || ($lastOfDay && $at >= $dailySince)
                || ($lastOfMonth && $at >= $monthlySince);

            if (! $keep) {
                $expired[] = $file;
            }
        }

        return array_reverse($expired);
    }
}
