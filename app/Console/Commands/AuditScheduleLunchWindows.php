<?php

namespace App\Console\Commands;

use App\Models\HR\EmployeeSchedule;
use Illuminate\Console\Command;

/**
 * Read-only: lists approved employee schedules whose lunch window is
 * malformed (half-filled, end not after start, over 3 h, or outside the
 * shift) so HR can correct them. DTR generation already ignores these.
 */
class AuditScheduleLunchWindows extends Command
{
    protected $signature = 'hr:audit-schedule-lunch';

    protected $description = 'List approved schedules with a malformed lunch window (read-only)';

    public function handle(): int
    {
        $rows = [];

        EmployeeSchedule::with('user:id,name')->where('status', 'approved')->each(function ($s) use (&$rows) {
            foreach ($s->daily_schedules ?? [] as $day => $d) {
                $ls = $d['lunch_start'] ?? null;
                $le = $d['lunch_end'] ?? null;
                if (! $ls && ! $le) {
                    continue;
                }

                $in = $d['time_in'] ?? null;
                $out = $d['time_out'] ?? null;
                $why = match (true) {
                    ! $ls || ! $le => 'half-filled',
                    $le <= $ls => 'end not after start',
                    $this->minutes($le) - $this->minutes($ls) > 180 => 'longer than 3 h',
                    $in && $out && $out > $in && ($ls < $in || $le > $out) => 'outside shift',
                    default => null,
                };

                if ($why) {
                    $rows[] = [$s->user_id, $s->user?->name, $s->id, $day, "{$ls} - {$le}", $why];
                }
            }
        });

        $this->table(['User', 'Name', 'Schedule', 'Day', 'Lunch', 'Problem'], $rows);
        $this->info(count($rows) . ' malformed lunch entries.');

        return self::SUCCESS;
    }

    private function minutes(string $t): int
    {
        [$h, $m] = array_map('intval', explode(':', $t));

        return $h * 60 + $m;
    }
}
