<?php

namespace App\Console\Commands\HR;

use App\Services\HR\LeaveCreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Lists every leave_credits row whose balance went negative (used more than was
 * ever granted) — typically a forced re-initialize that overwrote carried_over
 * after days were already deducted.
 *
 * Dry-run by default. --apply only auto-corrects auto-grant types (Wellness Leave):
 * it tops earned back up to the statutory days_per_year via an ADJUSTMENT
 * transaction, after backing the affected rows up to a private S3 key. Any other
 * negative (VL/SL/SPL/...) has no reference entitlement and is listed for manual
 * review only. leave_applications are never touched.
 */
class AuditNegativeLeaveBalances extends Command
{
    protected $signature = 'leave:audit-negative-balances
                            {--apply : Back up to S3 and correct the auto-correctable rows (default is a dry run)}
                            {--user=* : Limit --apply to these user ids (the report always lists everyone)}';

    protected $description = 'List negative leave balances; with --apply, restore the Wellness Leave entitlement on affected rows.';

    public function handle(LeaveCreditService $credits): int
    {
        $rows = $this->negativeRows();

        if ($rows->isEmpty()) {
            $this->info('No negative leave balances found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Credit', 'User', 'Name', 'Category', 'Type', 'Year', 'Earned', 'Carried', 'Used', 'Balance', 'Proposed fix'],
            $rows->map(fn ($r) => [
                $r->id, $r->user_id, $r->name, $r->emp_category, $r->code, $r->year,
                (float) $r->earned, (float) $r->carried_over, (float) $r->used, (float) $r->balance,
                $r->fix > 0 ? sprintf('earned +%s → balance %s', $r->fix, round($r->balance + $r->fix, 4)) : 'manual review',
            ])->all(),
        );

        $only      = array_map('intval', (array) $this->option('user'));
        $fixable   = $rows->filter(fn ($r) => $r->fix > 0 && (! $only || in_array((int) $r->user_id, $only, true)))->values();
        $this->line($rows->count().' negative row(s); '.$fixable->count().' auto-correctable'.($only ? ' within --user' : '').'.');

        if (! $this->option('apply')) {
            $this->warn('DRY RUN — nothing was changed. Re-run with --apply (optionally --user=ID) to back up to S3 and correct.');

            return self::SUCCESS;
        }

        if ($fixable->isEmpty()) {
            $this->warn('Nothing to apply.');

            return self::SUCCESS;
        }

        $path = 'backups/leave-audit/'.now()->format('Ymd_His').'/leave_credits.csv';
        Storage::disk('s3')->put($path, $this->toCsv(
            DB::table('leave_credits')->whereIn('id', $fixable->pluck('id'))->orderBy('id')->get(),
        ));

        if (! Storage::disk('s3')->exists($path)) {
            $this->error("Backup could not be verified at {$path}. Nothing was changed.");

            return self::FAILURE;
        }
        $this->line("Backed up {$fixable->count()} row(s) → {$path}");

        foreach ($fixable as $r) {
            $credits->adjustLeaveCredits(
                userId:        (int) $r->user_id,
                leaveTypeCode: $r->code,
                amount:        (float) $r->fix,
                remarks:       "Correction: restore {$r->days_per_year}-day {$r->code} entitlement (balance was negative after opening balance was overwritten below days already used)",
                year:          (int) $r->year,
            );
        }

        $this->info("Corrected {$fixable->count()} row(s).");

        return self::SUCCESS;
    }

    /**
     * Negative rows, each with `fix` = days to add to earned so the row reaches
     * its statutory entitlement — only for auto-grant types, and only when that
     * actually leaves the balance non-negative. 0 means manual review.
     */
    private function negativeRows(): Collection
    {
        return DB::table('leave_credits')
            ->join('users', 'users.id', '=', 'leave_credits.user_id')
            ->join('leave_types', 'leave_types.id', '=', 'leave_credits.leave_type_id')
            ->where('leave_credits.balance', '<', 0)
            ->orderBy('users.name')->orderBy('leave_credits.year')
            ->get([
                'leave_credits.id', 'leave_credits.user_id', 'users.name', 'users.emp_category',
                'leave_types.code', 'leave_types.days_per_year', 'leave_types.auto_grant_annual',
                'leave_credits.year', 'leave_credits.earned', 'leave_credits.carried_over',
                'leave_credits.used', 'leave_credits.forfeited', 'leave_credits.monetized', 'leave_credits.balance',
            ])
            ->map(function ($r) {
                $entitled  = (float) $r->earned + (float) $r->carried_over;
                $shortfall = $r->auto_grant_annual ? (float) $r->days_per_year - $entitled : 0.0;
                $consumed  = (float) $r->used + (float) $r->forfeited + (float) $r->monetized;

                $r->fix = ($shortfall > 0 && $entitled + $shortfall - $consumed >= 0) ? round($shortfall, 4) : 0.0;

                return $r;
            });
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
