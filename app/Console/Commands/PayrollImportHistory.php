<?php

namespace App\Console\Commands;

use App\Services\Payroll\Workbench\PayrollHistoryImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PayrollImportHistory extends Command
{
    protected $signature = 'payroll:import-history {file : Local path, or s3:<key> for a file already in the bucket}
        {--year=2026 : Year to use when a sheet header has none}
        {--month=* : Only these months (1-12)}
        {--sheet=* : MONTH=Sheet name to choose between duplicate month sheets, e.g. 10="OCTOBER"}
        {--apply : Write the periods (dry-run otherwise)}';

    protected $description = 'Import the accountant\'s monthly Excel payroll sheets as read-only historical periods';

    public function handle(PayrollHistoryImporter $importer): int
    {
        $arg = (string) $this->argument('file');
        $temp = null;
        if (str_starts_with($arg, 's3:')) {
            $key = substr($arg, 3);
            if (! Storage::disk('s3')->exists($key)) {
                $this->error("Not found on S3: {$key}");

                return self::FAILURE;
            }
            $temp = tempnam(sys_get_temp_dir(), 'payroll-hist-').'.xlsx';
            file_put_contents($temp, Storage::disk('s3')->get($key));
            $path = $temp;
            $name = basename($key);
        } else {
            if (! is_file($arg)) {
                $this->error("File not found: {$arg}");

                return self::FAILURE;
            }
            $path = $arg;
            $name = basename($arg);
        }

        $choices = [];
        foreach ((array) $this->option('sheet') as $pair) {
            [$m, $s] = array_pad(explode('=', $pair, 2), 2, null);
            if ($m && $s) {
                $choices[(int) $m] = trim($s, "\"' ");
            }
        }

        try {
            $apply = (bool) $this->option('apply');
            $r = $importer->run($path, $choices, $apply, null, $name, (int) $this->option('year'));
        } finally {
            $temp && @unlink($temp);
        }

        $only = array_map('intval', (array) $this->option('month'));
        $this->info($apply ? 'APPLIED' : 'DRY RUN');
        if ($r['backup']) {
            $this->line("Backup: {$r['backup']}");
        }
        foreach ($r['months'] as $m) {
            if ($only && ! in_array($m['month'], $only, true)) {
                continue;
            }
            $this->line(sprintf('%2d %-14s %-12s rows %-3d matched %-3d unmatched %-3d error cells %-3d %s', $m['month'], $m['sheet'], $m['payroll_no'] ?? '-', $m['rows'], $m['matched'],
                count($m['unmatched']), $m['error_cells'], $m['skipped_reason'] ? '['.$m['skipped_reason'].']' : ''));
            foreach ($m['unmatched'] as $n) {
                $this->line("     unmatched: {$n}");
            }
            foreach ($m['probable'] as $n) {
                $this->line("     probable match (check): {$n}");
            }
            if ($m['unmapped_columns']) {
                $this->line('     unmapped columns: '.implode(', ', $m['unmapped_columns']));
            }
        }
        if (! $apply) {
            $this->comment('Re-run with --apply to write.');
        }

        return self::SUCCESS;
    }
}
