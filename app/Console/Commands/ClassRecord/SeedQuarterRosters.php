<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Services\ClassRecord\QuarterRosterSeeder;
use Illuminate\Console\Command;

class SeedQuarterRosters extends Command
{
    protected $signature = 'class-record:seed-quarter-rosters {--apply : Write the rosters (default is a dry run)}';

    protected $description = 'One-off backfill: seed Q2–Q4 rosters that have no students from the nearest earlier quarter, for current-school-year records.';

    public function handle(QuarterRosterSeeder $seeder): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLYING' : 'DRY RUN (pass --apply to write)');

        $quarters = ClassRecordQuarter::with('classRecord.schoolYear')
            ->where('quarter', '>', 1)
            ->where('is_locked', false)
            ->whereDoesntHave('students')
            ->whereHas('classRecord.schoolYear', fn ($q) => $q->where('is_current', true))
            ->orderBy('class_record_id')->orderBy('quarter')
            ->get();

        $rows = [];
        $total = 0;

        foreach ($quarters as $quarter) {
            $source = $seeder->sourceFor($quarter);
            if (! $source) {
                continue;
            }

            $count = $apply
                ? $seeder->seedIfEmpty($quarter->classRecord, $quarter)
                : $source->students()->where('is_active', true)->whereNotNull('student_id')->count();

            $total += $count;
            $rows[] = [
                $quarter->class_record_id,
                $quarter->classRecord->display_name ?? $quarter->classRecord->subject_name,
                "Q{$source->quarter} -> Q{$quarter->quarter}",
                $count,
            ];
        }

        $rows
            ? $this->table(['Record', 'Name', 'Seed', 'Students'], $rows)
            : $this->line('Nothing to seed.');
        $this->info(($apply ? 'Seeded ' : 'Would seed ').count($rows)." quarter(s), {$total} student row(s).");

        return self::SUCCESS;
    }
}
