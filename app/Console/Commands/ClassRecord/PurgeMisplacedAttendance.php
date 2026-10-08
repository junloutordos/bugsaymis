<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeMisplacedAttendance extends Command
{
    protected $signature = 'class-record:purge-misplaced-attendance {--apply : Write the changes (default is a dry run)}';

    protected $description = 'One-off cleanup: Homeroom-synced attendance in a quarter whose date range does not contain the date. Rows that leaked into a LATER quarter are deleted; rows stranded in an EARLIER quarter are moved to the right one. Teacher-edited and resolved cells are never touched.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLYING' : 'DRY RUN (pass --apply to write)');

        $dates = ClassRecordAttendanceDate::with('quarter.classRecord')
            ->whereHas('quarter', fn ($q) => $q->where('is_locked', false))
            ->whereHas('quarter.classRecord.schoolYear', fn ($q) => $q->where('is_current', true))
            ->get();

        $calendar = [];
        $stats = ['deleted' => 0, 'moved' => 0, 'duplicate' => 0, 'stuck' => 0, 'kept' => 0, 'dates' => 0];
        $perQuarter = [];

        foreach ($dates as $date) {
            $syId = $date->quarter->classRecord->school_year_id;
            $day = $date->date->toDateString();
            $correct = (int) ($calendar[$syId][$day] ??= SchoolYearQuarter::where('school_year_id', $syId)
                ->where(fn ($q) => $q->whereNotNull('start_date')->orWhereNotNull('end_date'))
                ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $day))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $day))
                ->orderBy('quarter')
                ->value('quarter') ?? 0);
            $current = (int) $date->quarter->quarter;

            if ($correct === 0 || $correct === $current) {
                continue;
            }

            $disposable = $date->records()
                ->where('synced_from_homeroom', true)
                ->where('excused_status', 'n_a')
                ->whereNull('admission_slip_id')
                ->whereNull('clinic_consultation_id')
                ->where('incomplete_uniform', false)
                ->whereNull('remarks');

            $rows = (clone $disposable)->with('student:id,student_id')->get();
            $stats['kept'] += $date->records()->count() - $rows->count();
            $label = $current > $correct ? "Q{$current} (leaked, belongs to Q{$correct})" : "Q{$current} (stranded, belongs to Q{$correct})";

            DB::transaction(function () use ($apply, $date, $rows, $current, $correct, $day, &$stats, &$perQuarter, $label) {
                $target = $current < $correct
                    ? ClassRecordQuarter::where('class_record_id', $date->quarter->class_record_id)
                        ->where('quarter', $correct)->where('is_locked', false)->first()
                    : null;
                $targetDate = null;

                foreach ($rows as $row) {
                    $perQuarter[$label] = ($perQuarter[$label] ?? 0) + 1;

                    if ($current > $correct) {
                        $stats['deleted']++;
                        $apply && $row->delete();
                        continue;
                    }

                    $targetStudent = $target && $row->student?->student_id
                        ? ClassRecordStudent::where('class_record_quarter_id', $target->id)
                            ->where('student_id', $row->student->student_id)->where('is_active', true)->first()
                        : null;

                    if (! $targetStudent) {
                        $stats['stuck']++;
                        continue;
                    }

                    if (! $apply) {
                        $exists = ($existing = ClassRecordAttendanceDate::where('class_record_quarter_id', $target->id)
                            ->where('subject_id', $date->subject_id)->where('date', $day)->first())
                            && ClassRecordAttendanceRecord::where('class_record_attendance_date_id', $existing->id)
                                ->where('class_record_student_id', $targetStudent->id)->exists();
                        $stats[$exists ? 'duplicate' : 'moved']++;
                        continue;
                    }

                    $targetDate ??= ClassRecordAttendanceDate::firstOrCreate(
                        ['class_record_quarter_id' => $target->id, 'subject_id' => $date->subject_id, 'date' => $day],
                        ['sort_order' => (ClassRecordAttendanceDate::where('class_record_quarter_id', $target->id)
                            ->where('subject_id', $date->subject_id)->max('sort_order') ?? 0) + 1],
                    );
                    $created = ClassRecordAttendanceRecord::firstOrCreate(
                        ['class_record_attendance_date_id' => $targetDate->id, 'class_record_student_id' => $targetStudent->id],
                        ['status' => $row->status, 'synced_from_homeroom' => true],
                    );
                    $stats[$created->wasRecentlyCreated ? 'moved' : 'duplicate']++;
                    $row->delete();
                }

                if ($apply && ! $date->records()->exists()) {
                    $date->delete();
                    $stats['dates']++;
                }
            });
        }

        foreach ($perQuarter as $label => $count) {
            $this->line("  {$label}: {$count} row(s)");
        }
        $verb = $apply ? '' : 'would be ';
        $this->info("Rows {$verb}deleted (leaked forward): {$stats['deleted']}; moved to correct quarter: {$stats['moved']}; already in correct quarter (source dropped): {$stats['duplicate']}; unmovable, left in place: {$stats['stuck']}; teacher-edited/resolved kept: {$stats['kept']}; emptied dates removed: {$stats['dates']}.");

        return self::SUCCESS;
    }
}
