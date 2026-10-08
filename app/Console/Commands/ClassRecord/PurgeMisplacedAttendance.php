<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeMisplacedAttendance extends Command
{
    protected $signature = 'class-record:purge-misplaced-attendance {--apply : Delete the rows (default is a dry run)}';

    protected $description = 'One-off cleanup: remove Homeroom-synced attendance that landed in a quarter whose date range does not contain the date. Teacher-edited and resolved cells are kept and listed.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLYING' : 'DRY RUN (pass --apply to delete)');

        $dates = ClassRecordAttendanceDate::with('quarter.classRecord')
            ->whereHas('quarter', fn ($q) => $q->where('is_locked', false))
            ->whereHas('quarter.classRecord.schoolYear', fn ($q) => $q->where('is_current', true))
            ->get();

        $calendar = [];
        $removable = 0;
        $kept = 0;
        $emptyDates = 0;
        $perQuarter = [];

        foreach ($dates as $date) {
            $syId = $date->quarter->classRecord->school_year_id;
            $day = $date->date->toDateString();
            $correct = $calendar[$syId][$day] ??= SchoolYearQuarter::where('school_year_id', $syId)
                ->where(fn ($q) => $q->whereNotNull('start_date')->orWhereNotNull('end_date'))
                ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $day))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $day))
                ->orderBy('quarter')
                ->value('quarter') ?? 0;

            if ($correct === 0 || (int) $correct === (int) $date->quarter->quarter) {
                continue;
            }

            $records = $date->records();
            $disposable = (clone $records)
                ->where('synced_from_homeroom', true)
                ->where('excused_status', 'n_a')
                ->whereNull('admission_slip_id')
                ->whereNull('clinic_consultation_id')
                ->where('incomplete_uniform', false)
                ->whereNull('remarks');

            $disposableCount = (clone $disposable)->count();
            $keptCount = (clone $records)->count() - $disposableCount;
            $removable += $disposableCount;
            $kept += $keptCount;
            $key = "Q{$date->quarter->quarter} (date belongs to Q{$correct})";
            $perQuarter[$key] = ($perQuarter[$key] ?? 0) + $disposableCount;

            if ($keptCount === 0) {
                $emptyDates++;
            }

            if ($apply) {
                DB::transaction(function () use ($disposable, $date, $keptCount) {
                    $disposable->delete();
                    if ($keptCount === 0) {
                        $date->delete();
                    }
                });
            }
        }

        foreach ($perQuarter as $label => $count) {
            $this->line("  {$label}: {$count} row(s)");
        }
        $this->info(($apply ? 'Deleted ' : 'Would delete ')."{$removable} row(s) and {$emptyDates} date(s); {$kept} teacher-edited/resolved row(s) kept.");

        return self::SUCCESS;
    }
}
