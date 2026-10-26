<?php

namespace App\Console\Commands;

use App\Models\ErrorReport;
use App\Services\ErrorReportService;
use Illuminate\Console\Command;

/**
 * One-off catch-up: reporters whose error reports were resolved before reporter notifications existed (or outside
 * the MIS screen) get ONE bell notification and ONE email listing all of them. Dry-run unless --apply.
 */
class NotifyResolvedErrorReports extends Command
{
    protected $signature = 'error-reports:notify-resolved {--apply : Send the notifications and emails (default is a dry run)}';

    protected $description = 'Send each reporter one digest of their resolved error reports that never got a resolved notice';

    public function handle(ErrorReportService $service): int
    {
        $apply = (bool) $this->option('apply');

        $byReporter = ErrorReport::with('reporter:id,name,email,status')
            ->where('status', 'resolved')->whereNull('reporter_notified_at')
            ->orderBy('id')->get()->groupBy('user_id');

        $rows = [];
        $people = 0;
        $reportCount = 0;
        foreach ($byReporter as $reports) {
            $reporter = $reports->first()->reporter;
            $dates = $reports->pluck('resolved_at')->filter()->sort();
            $range = $dates->isEmpty() ? '—' : $dates->first()->format('Y-m-d').($dates->count() > 1 ? ' to '.$dates->last()->format('Y-m-d') : '');
            $skip = ! $reporter ? 'no reporter' : ($reporter->status === 'inactive' ? 'inactive account' : (blank($reporter->email) ? 'no email' : null));

            if (! $skip && $apply) {
                try {
                    $service->notifyResolvedDigest($reporter, $reports);
                    ErrorReport::whereIn('id', $reports->pluck('id'))->update(['reporter_notified_at' => now()]);
                } catch (\Throwable $e) {
                    $skip = 'failed: '.$e->getMessage();
                }
            }
            if (! $skip) {
                $people++;
                $reportCount += $reports->count();
            }
            $rows[] = [$reporter?->name ?? "user #{$reports->first()->user_id}", $reports->count(), $range, $skip ?? ($apply ? 'sent' : 'would send')];
        }

        $this->table(['Reporter', 'Reports', 'Resolved', 'Result'], $rows);
        $this->info(($apply ? 'Sent' : 'Dry run: would send')." {$people} digest(s) covering {$reportCount} report(s); ".count($rows).' reporter(s) listed.');

        return self::SUCCESS;
    }
}
