<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordIlaDate;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateIlaDates extends Command
{
    protected $signature = 'class-record:generate-ila-dates
                            {--date= : Generate for a single target date (Y-m-d) instead of the rolling window.}
                            {--days=10 : When no --date is given, how many days ahead (inclusive of today) to generate.}';

    protected $description = 'Auto-create ILA date entries for every class record whose subject has a scheduled ILP period, generated ahead of time so the graded/non-graded decision can be locked in by the WAT plotting deadline (12:00 NN the Friday before).';

    public function handle(): int
    {
        $dates = $this->option('date')
            ? collect([Carbon::parse($this->option('date'))])
            : collect(range(0, max(0, (int) $this->option('days') - 1)))
                ->map(fn ($offset) => Carbon::today()->addDays($offset));

        $term = AcademicTerm::where('is_current', true)->first();
        if (! $term) {
            $this->info('No current academic term — nothing to do.');

            return self::SUCCESS;
        }

        $totalCreated = 0;
        $totalSkipped = 0;

        foreach ($dates as $date) {
            [$created, $skipped] = $this->generateForDate($date, $term);
            $totalCreated += $created;
            $totalSkipped += $skipped;
        }

        $this->info("ILA dates generated across {$dates->count()} day(s): {$totalCreated} class record(s) processed, {$totalSkipped} skipped (no class record, no matching quarter, or locked quarter).");

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} [created, skipped] */
    private function generateForDate(Carbon $date, AcademicTerm $term): array
    {
        $dayOfWeek = $date->format('l'); // "Monday", "Tuesday", …

        $schedules = ClassSchedule::ilp()
            ->occupying()
            ->forTerm($term->id)
            ->onDay($dayOfWeek)
            ->whereHas('subject', fn ($q) => $q->where('has_ilp', true))
            ->get();

        $created = 0;
        $skipped = 0;

        foreach ($schedules as $schedule) {
            $classRecord = ClassRecord::where('subject_id', $schedule->subject_id)
                ->where('section_id', $schedule->section_id)
                ->where('teacher_id', $schedule->user_id)
                ->where('school_year_id', $term->school_year_id)
                ->where('status', '<>', 'archived')
                ->first();

            if (! $classRecord) {
                $skipped++;
                continue;
            }

            $quarter = $this->quarterFor($classRecord, $date);
            if (! $quarter) {
                $skipped++;
                continue;
            }

            $wasRemoved = DB::table('class_record_ila_removed_dates')
                ->where('class_record_quarter_id', $quarter->id)
                ->where('date', $date->toDateString())
                ->exists();
            if ($wasRemoved) {
                $skipped++;
                continue;
            }

            $maxOrder = ClassRecordIlaDate::where('class_record_quarter_id', $quarter->id)
                ->max('sort_order') ?? 0;

            $ilaDate = ClassRecordIlaDate::firstOrCreate(
                ['class_record_quarter_id' => $quarter->id, 'date' => $date->toDateString()],
                ['sort_order' => $maxOrder + 1, 'is_auto_generated' => true]
            );
            $ilaDate->seedDefaultCompliance();
            $created++;
        }

        return [$created, $skipped];
    }

    /**
     * The quarter this date belongs to, from the school-year quarter calendar.
     * The quarter row is created on demand (they're otherwise made lazily when a
     * teacher first opens a tab) and a locked quarter is never written to.
     * With no calendar configured for the school year, falls back to the single
     * unlocked quarter — the pre-calendar behavior.
     */
    private function quarterFor(ClassRecord $classRecord, Carbon $date): ?ClassRecordQuarter
    {
        $syId = (int) $classRecord->school_year_id;

        if (! SchoolYearQuarter::hasCalendar($syId)) {
            return $this->activeQuarterFor($classRecord);
        }

        $number = SchoolYearQuarter::quarterForDate($syId, $date->toDateString());
        if (! $number) {
            return null;
        }

        $quarter = ClassRecordQuarter::firstOrCreate(
            ['class_record_id' => $classRecord->id, 'quarter' => $number],
            ['is_locked' => false]
        );

        return $quarter->is_locked ? null : $quarter;
    }

    private function activeQuarterFor(ClassRecord $classRecord): ?ClassRecordQuarter
    {
        $quarters = ClassRecordQuarter::where('class_record_id', $classRecord->id)->get();
        $unlocked = $quarters->where('is_locked', false);

        return $unlocked->count() === 1 ? $unlocked->first() : null;
    }
}
