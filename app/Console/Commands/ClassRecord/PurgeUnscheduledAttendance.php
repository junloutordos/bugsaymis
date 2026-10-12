<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\FacultyLoading\ClassSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PurgeUnscheduledAttendance extends Command
{
    protected $signature = 'class-record:purge-unscheduled-attendance {record : Class record id} {--apply : Write the changes (default is a dry run)}';

    protected $description = 'One-off cleanup for one class record: attendance dates that Homeroom sync auto-added on a weekday the record teacher has no active regular class. Dates holding any teacher-edited or resolved cell are never touched.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $record = ClassRecord::with('coTeachers')->findOrFail((int) $this->argument('record'));
        $this->info(($apply ? 'APPLYING' : 'DRY RUN (pass --apply to write)')." — record #{$record->id} {$record->subject_name}");

        $dates = ClassRecordAttendanceDate::whereHas('quarter', fn ($q) => $q->where('class_record_id', $record->id)->where('is_locked', false))
            ->with('quarter')->orderBy('date')->get();

        $deleted = 0;
        $kept = 0;

        foreach ($dates as $date) {
            $subjectId = $date->subject_id ?? $record->subject_id;
            $teacherIds = $record->coTeachers->isNotEmpty()
                ? $record->coTeachers->where('subject_id', $subjectId)->pluck('user_id')->filter()->all()
                : array_filter([$record->teacher_id]);

            $scheduled = ClassSchedule::classes()->active()
                ->where('session_type', 'regular')
                ->where('section_id', $record->section_id)
                ->where('subject_id', $subjectId)
                ->when($record->school_year_id, fn ($q, $sy) => $q->where('school_year_id', $sy))
                ->when($teacherIds, fn ($q) => $q->whereIn('user_id', $teacherIds))
                ->onDay(Carbon::parse($date->date)->format('l'))
                ->exists();

            if ($scheduled) {
                continue;
            }

            $touched = $date->records()->where(fn ($q) => $q
                ->where('synced_from_homeroom', false)
                ->orWhere('excused_status', '<>', 'n_a')
                ->orWhereNotNull('admission_slip_id')
                ->orWhereNotNull('clinic_consultation_id')
                ->orWhere('incomplete_uniform', true)
                ->orWhereNotNull('remarks'))->exists();

            $label = $date->date->toDateString().' ('.$date->date->format('D').') Q'.$date->quarter->quarter;

            if ($touched) {
                $kept++;
                $this->line("  keep   {$label} — has teacher-edited/resolved cells");
                continue;
            }

            $this->line("  ".($apply ? 'delete' : 'would delete')." {$label}");
            if ($apply) {
                $date->records()->delete();
                $date->delete();
            }
            $deleted++;
        }

        $this->info(($apply ? 'Deleted' : 'Would delete')." {$deleted} date(s); kept {$kept} with teacher-edited cells.");

        return self::SUCCESS;
    }
}
