<?php

namespace App\Console\Commands;

use App\Models\AMS\Activity;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Services\HomeroomAttendance\AmsActivityHomeroomSync;
use Illuminate\Console\Command;

/** SWR-2026-0045 backfill: write AMS student attendance recorded before the live sync existed into Homeroom activity logs. */
class SyncAmsActivityToHomeroom extends Command
{
    protected $signature = 'ams:sync-homeroom-activity {--activity= : Only this AMS activity id} {--apply : Write (default is a dry run that only lists)} {--user= : User id recorded as the log creator (required with --apply)}';

    protected $description = 'Sync AMS student attendance into Homeroom activity attendance (dry run unless --apply)';

    public function handle(AmsActivityHomeroomSync $sync): int
    {
        $apply = (bool) $this->option('apply');
        $userId = (int) $this->option('user');
        if ($apply && ! $userId) {
            $this->error('--user=<id> is required with --apply.');

            return self::FAILURE;
        }

        $activities = Activity::query()
            ->where('status', '<>', Activity::STATUS_CANCELLED)
            ->whereDate('end_date', '>=', AdmissionSlip::ACTIVITY_SLIPS_FROM)
            ->whereHas('studentAttendance', fn ($q) => $q->where('attended', 'yes'))
            ->when($this->option('activity'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('start_date')
            ->get();

        foreach ($activities as $activity) {
            $n = $apply ? $sync->sync($activity, $userId) : null;
            $this->line(sprintf('#%d %s (%s → %s)%s', $activity->id, $activity->title, $activity->start_date->toDateString(), $activity->end_date->toDateString(), $apply ? " — {$n} section-day(s) written" : ''));
        }

        $this->info($apply ? 'Done.' : 'Dry run: '.$activities->count().' activities would be synced. Re-run with --apply --user=<id>.');

        return self::SUCCESS;
    }
}
