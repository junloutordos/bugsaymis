<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixIlaQuarters extends Command
{
    protected $signature = 'class-record:fix-ila-quarters {--commit : Apply the moves (default is a dry run)}';

    protected $description = 'Move auto-generated ILA dates that landed in the wrong quarter (per the school-year quarter calendar) to the right one. Dates a teacher has touched are reported, never moved.';

    public function handle(): int
    {
        $commit = (bool) $this->option('commit');
        $moved = 0;
        $kept = [];
        $blocked = 0;

        ClassRecordIlaDate::with(['quarter.classRecord', 'records'])
            ->where('is_auto_generated', true)
            ->orderBy('id')
            ->chunkById(500, function ($dates) use ($commit, &$moved, &$kept, &$blocked) {
                foreach ($dates as $ila) {
                    $record = $ila->quarter?->classRecord;
                    if (! $record) {
                        continue;
                    }
                    $target = SchoolYearQuarter::quarterForDate((int) $record->school_year_id, $ila->date->toDateString());
                    if (! $target || $target === (int) $ila->quarter->quarter) {
                        continue;
                    }

                    $touched = $ila->title !== null || $ila->is_graded || $ila->class_record_assessment_id
                        || $ila->records->contains(fn ($r) => $r->status !== 'compliant');
                    if ($touched) {
                        $kept[] = "record {$record->id} {$ila->date->toDateString()} (Q{$ila->quarter->quarter}→Q{$target}): teacher-edited";
                        continue;
                    }

                    $targetQuarter = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $target)->first();
                    if ($targetQuarter?->is_locked
                        || ($targetQuarter && ClassRecordIlaDate::where('class_record_quarter_id', $targetQuarter->id)->where('date', $ila->date->toDateString())->exists())) {
                        $blocked++;
                        $kept[] = "record {$record->id} {$ila->date->toDateString()} (Q{$ila->quarter->quarter}→Q{$target}): target locked or date already exists";
                        continue;
                    }

                    $moved++;
                    if (! $commit) {
                        continue;
                    }

                    DB::transaction(function () use ($ila, $record, $target) {
                        $targetQuarter = ClassRecordQuarter::firstOrCreate(
                            ['class_record_id' => $record->id, 'quarter' => $target],
                            ['is_locked' => false]
                        );
                        // Default records point at the old quarter's roster rows — drop and reseed on the new roster.
                        $ila->records()->delete();
                        $ila->update([
                            'class_record_quarter_id' => $targetQuarter->id,
                            'sort_order' => (int) ClassRecordIlaDate::where('class_record_quarter_id', $targetQuarter->id)->max('sort_order') + 1,
                        ]);
                        $ila->seedDefaultCompliance();
                    });
                }
            });

        $this->info(($commit ? 'Moved' : 'Would move')." {$moved} ILA date(s).");
        foreach ($kept as $line) {
            $this->line("  skipped — {$line}");
        }

        return self::SUCCESS;
    }
}
