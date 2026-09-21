<?php

namespace App\Console\Commands\HR;

use App\Services\HR\LeaveCreditService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * One-time cleanup: COS personnel are not entitled to leave credits, so remove
 * the leave_credits, leave_credit_transactions and (COS Teaching) Service Credit
 * records they accumulated before that rule existed.
 *
 * Dry-run by default. --apply first exports every affected row to a private S3
 * key, verifies the upload, and only then deletes inside one DB transaction.
 * leave_applications are never touched.
 */
class CleanupCosLeaveCredits extends Command
{
    protected $signature = 'leave:cleanup-cos-credits
                            {--apply : Back up to S3 and delete (default is a dry run)}';

    protected $description = 'Remove leave credits, credit transactions and Service Credit records held by COS personnel (not entitled).';

    public function handle(): int
    {
        $cosIds        = DB::table('users')->whereIn('emp_category', LeaveCreditService::COS_CATEGORIES)->pluck('id')->all();
        $cosTeacherIds = DB::table('users')->where('emp_category', 'COS Teaching')->pluck('id')->all();

        $sets = [
            'leave_credits'             => DB::table('leave_credits')->whereIn('user_id', $cosIds),
            'leave_credit_transactions' => DB::table('leave_credit_transactions')->whereIn('user_id', $cosIds),
            'service_credit_records'    => DB::table('service_credit_records')->whereIn('user_id', $cosTeacherIds),
        ];

        $this->report($sets);

        if (! $this->option('apply')) {
            $this->warn('DRY RUN — nothing was changed. Re-run with --apply to back up to S3 and delete.');

            return self::SUCCESS;
        }

        $base = 'backups/leave-cleanup/'.now()->format('Ymd_His');

        foreach ($sets as $table => $query) {
            $rows = (clone $query)->orderBy('id')->get();
            if ($rows->isEmpty()) {
                continue;
            }

            $path = "{$base}/{$table}.csv";
            Storage::disk('s3')->put($path, $this->toCsv($rows));

            if (! Storage::disk('s3')->exists($path)) {
                $this->error("Backup for {$table} could not be verified at {$path}. Nothing was deleted.");

                return self::FAILURE;
            }

            $this->line("Backed up {$rows->count()} row(s) of {$table} → {$path}");
        }

        try {
            DB::transaction(function () use ($sets) {
                foreach ($sets as $table => $query) {
                    $this->info('Deleted '.(clone $query)->delete()." row(s) from {$table}");
                }
            });
        } catch (QueryException $e) {
            $this->error('Delete aborted — nothing was removed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Cleanup complete.');

        return self::SUCCESS;
    }

    /** Dry-run / pre-apply summary: counts per table, plus per-category detail. */
    private function report(array $sets): void
    {
        $this->table(['Table', 'Rows to remove'], collect($sets)
            ->map(fn ($query, $table) => [$table, (clone $query)->count()])->values()->all());

        $credits = DB::table('leave_credits')
            ->join('users', 'users.id', '=', 'leave_credits.user_id')
            ->whereIn('users.emp_category', LeaveCreditService::COS_CATEGORIES)
            ->groupBy('users.emp_category')
            ->selectRaw('users.emp_category, COUNT(*) AS credit_rows, COALESCE(SUM(leave_credits.earned + leave_credits.carried_over), 0) AS available, COALESCE(SUM(leave_credits.used), 0) AS used')
            ->get();

        $this->table(['Category', 'leave_credits rows', 'Available days', 'Used days'], $credits
            ->map(fn ($r) => [$r->emp_category, $r->credit_rows, (float) $r->available, (float) $r->used])->all());

        $records = DB::table('service_credit_records')
            ->join('users', 'users.id', '=', 'service_credit_records.user_id')
            ->where('users.emp_category', 'COS Teaching')
            ->groupBy('service_credit_records.status')
            ->selectRaw('service_credit_records.status, COUNT(*) AS n')
            ->get();

        $this->table(['Service Credit status (COS Teaching)', 'Records'], $records
            ->map(fn ($r) => [$r->status, $r->n])->all());
    }

    private function toCsv(Collection $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_keys((array) $rows->first()), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_values((array) $row), ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
