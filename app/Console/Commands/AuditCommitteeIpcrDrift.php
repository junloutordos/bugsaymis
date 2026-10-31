<?php

namespace App\Console\Commands;

use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Console\Command;

/**
 * Read-only audit of the Committee -> Employee Function -> IPCR V2 chain (use --fix to re-sync affected members).
 * Finds: active seats whose member has an IPCR V2 but no matching support item; committee-sourced functions or items
 * whose seat is gone or ended; and members whose Core weights don't total 100%.
 */
class AuditCommitteeIpcrDrift extends Command
{
    protected $signature = 'committees:audit-ipcr {--fix : Re-sync the affected members}';
    protected $description = 'Report (and optionally fix) drift between committee seats and IPCR V2 items';

    public function handle(CommitteeIpcrSyncService $sync): int
    {
        $term   = AcademicTerm::where('is_current', true)->first();
        $period = IPCRRatingPeriod::forTerm($term);
        if (! $term || ! $period) {
            $this->warn('No current term / rating period.');

            return self::SUCCESS;
        }

        $affected = collect();
        $records  = IpcrV2Record::where('rating_period_id', $period->id)->get()->keyBy('user_id');

        // 1. Active seats without an item on a record that exists.
        $seats = FacultyCommitteeAssignment::where('academic_term_id', $term->id)->where('status', 'active')->get();
        foreach ($seats as $seat) {
            $record = $records->get($seat->user_id);
            if (! $record || ! $record->isMutable()) {
                continue;
            }
            $function = EmployeeFunction::where('sync_source_key', 'committee_assignment:' . $seat->id)->where('user_id', $seat->user_id)->first();
            $hasItem  = $function && IpcrV2SupportItem::where('ipcr_v2_id', $record->id)->where('employee_function_id', $function->id)->exists();
            $hasCore  = $function && \App\Models\IPCRV2\IpcrV2CoreItem::where('ipcr_v2_id', $record->id)->where('employee_function_id', $function->id)->exists();
            if (! $hasItem && ! $hasCore) {
                $this->line("MISSING  seat #{$seat->id} ({$seat->committee_name}) user #{$seat->user_id} has no IPCR item");
                $affected->push($seat->user_id);
            }
        }

        // 2. Committee-sourced functions whose seat is gone or no longer active.
        EmployeeFunction::where('sync_source_key', 'like', 'committee_assignment:%')->where('academic_term_id', $term->id)->get()
            ->each(function (EmployeeFunction $f) use (&$affected) {
                $id = (int) substr($f->sync_source_key, strlen('committee_assignment:'));
                $seat = FacultyCommitteeAssignment::find($id);
                if (! $seat || $seat->status !== 'active') {
                    $this->line("STALE    function #{$f->id} ({$f->label}) user #{$f->user_id}: seat " . ($seat ? 'ended' : 'missing'));
                    $affected->push($f->user_id);
                }
            });

        // 3. Duplicate committee rows (the old double-count): a "Committee Load" function next to per-seat functions.
        EmployeeFunction::where('academic_term_id', $term->id)->where('label', 'Committee Load')->where('sync_source_key', 'like', 'load_assignment:%')->get()
            ->each(function (EmployeeFunction $f) use (&$affected) {
                $this->line("DUP      function #{$f->id} 'Committee Load' user #{$f->user_id} (double-counted committee load)");
                $affected->push($f->user_id);
            });

        // 4. Core weights that don't total 100.
        foreach ($records as $userId => $record) {
            $sum = (float) $record->coreItems()->sum('weight_percent');
            if ($record->coreItems()->exists() && abs($sum - 100) > 0.5) {
                $this->line("WEIGHT   IPCR #{$record->id} user #{$userId}: Core weights total {$sum}%");
                $affected->push($userId);
            }
        }

        $affected = $affected->unique()->values();
        $this->info($affected->count() . ' member(s) with drift.');

        if ($this->option('fix') && $affected->isNotEmpty()) {
            foreach (User::whereIn('id', $affected)->get() as $user) {
                $sync->syncForUser($user);
            }
            $this->info('Re-synced.');
        }

        return self::SUCCESS;
    }
}
