<?php

namespace App\Console\Commands;

use App\Models\ErrorReport;
use App\Services\ErrorReportService;
use Illuminate\Console\Command;

/**
 * One-off: tell reporters whose error report was resolved before reporter notifications existed
 * (or that was resolved outside the MIS screen) that it is resolved. Dry-run unless --apply.
 */
class NotifyResolvedErrorReports extends Command
{
    protected $signature = 'error-reports:notify-resolved {--apply : Send the notifications and emails (default is a dry run)}';

    protected $description = 'Notify reporters of resolved error reports that never got a resolved notice';

    public function handle(ErrorReportService $service): int
    {
        $apply = (bool) $this->option('apply');

        $reports = ErrorReport::with('reporter:id,name,email,status')
            ->where('status', 'resolved')->whereNull('reporter_notified_at')
            ->orderBy('id')->get();

        $rows = [];
        $sent = 0;
        foreach ($reports as $r) {
            $reporter = $r->reporter;
            $skip = ! $reporter ? 'no reporter' : ($reporter->status === 'inactive' ? 'inactive account' : (blank($reporter->email) ? 'no email' : null));
            $rows[] = [$r->report_no, $reporter?->name ?? '—', $r->resolved_at?->format('Y-m-d') ?? '—', $skip ?? ($apply ? 'sent' : 'would send')];
            if ($skip || ! $apply) {
                continue;
            }
            $service->notifyReporter($r, 'resolved');
            $r->forceFill(['reporter_notified_at' => now()])->save();
            $sent++;
        }

        $this->table(['Report', 'Reporter', 'Resolved', 'Result'], $rows);
        $this->info(($apply ? "Notified {$sent}" : 'Dry run: '.count(array_filter($rows, fn ($x) => $x[3] === 'would send')).' would be notified').' of '.count($rows).' resolved report(s).');

        return self::SUCCESS;
    }
}
