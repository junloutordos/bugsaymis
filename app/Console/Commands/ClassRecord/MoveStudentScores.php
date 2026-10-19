<?php

namespace App\Console\Commands\ClassRecord;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MoveStudentScores extends Command
{
    protected $signature = 'class-records:move-student-scores
        {--from= : students.id whose roster rows hold the scores}
        {--to= : students.id who should own them}
        {--records= : Comma-separated class_records.id to correct}
        {--apply : Write the change (default is a dry run)}';

    protected $description = 'Move every score on one student\'s roster rows to another student in the same class records (a grade entered against the wrong student). The source rows are deactivated; locked quarters are included because the records are named explicitly.';

    public function handle(): int
    {
        $from = (int) $this->option('from');
        $to = (int) $this->option('to');
        $records = collect(explode(',', (string) $this->option('records')))->filter()->map(fn ($v) => (int) $v)->all();
        if (! $from || ! $to || $from === $to || $records === []) {
            $this->error('--from, --to (different students) and --records are required.');

            return self::FAILURE;
        }

        $template = DB::table('class_record_students')->where('student_id', $to)->orderBy('id')->first();
        $student = DB::table('students')->where('id', $to)->first();
        if (! $student) {
            $this->error("Student {$to} not found.");

            return self::FAILURE;
        }

        $plan = [];
        foreach ($records as $recordId) {
            $record = DB::table('class_records')->where('id', $recordId)->first();
            $enrolled = $record && DB::table('student_enrollments')->where('student_id', $to)
                ->where('school_year_id', $record->school_year_id)->where('section_id', $record->section_id)->where('status', 'enrolled')->exists();
            if (! $enrolled) {
                $this->error("R{$recordId}: student {$to} is not enrolled in this record's section — aborting, nothing written.");

                return self::FAILURE;
            }

            $sources = DB::table('class_record_students as c')->join('class_record_quarters as q', 'q.id', '=', 'c.class_record_quarter_id')
                ->where('q.class_record_id', $recordId)->where('c.student_id', $from)
                ->get(['c.*', 'q.quarter', 'q.is_locked']);

            foreach ($sources as $src) {
                $scoreIds = DB::table('class_record_scores')->where('class_record_student_id', $src->id)->whereNotNull('score')->pluck('id', 'class_record_assessment_id');
                $target = DB::table('class_record_students')->where('class_record_quarter_id', $src->class_record_quarter_id)->where('student_id', $to)->first();
                $clash = $target
                    ? DB::table('class_record_scores')->where('class_record_student_id', $target->id)->whereNotNull('score')->whereIn('class_record_assessment_id', $scoreIds->keys())->count()
                    : 0;
                if ($clash > 0) {
                    $this->error("R{$recordId} Q{$src->quarter}: target already has {$clash} score(s) on the same assessments — aborting, nothing written.");

                    return self::FAILURE;
                }
                $plan[] = compact('src', 'target', 'scoreIds');
                $this->line(sprintf(
                    'R%d Q%d%s  S%d C%d -> S%d %s  scores=%d',
                    $recordId, $src->quarter, $src->is_locked ? ' (LOCKED)' : '', $from, $src->id, $to,
                    $target ? "C{$target->id}" : '(new row)', $scoreIds->count(),
                ));
            }
        }

        $total = collect($plan)->sum(fn ($p) => $p['scoreIds']->count());
        $this->info(sprintf('%d row(s), %d score(s) to move%s.', count($plan), $total, $this->option('apply') ? '' : ' (dry run — pass --apply)'));
        if (! $this->option('apply') || $plan === []) {
            return self::SUCCESS;
        }

        $srcIds = array_map(fn ($p) => $p['src']->id, $plan);
        $key = 'backups/class-record-move-scores-'.now()->format('Ymd-His').'.json';
        Storage::disk('s3')->put($key, json_encode([
            'from' => $from, 'to' => $to, 'taken_at' => now()->toIso8601String(),
            'rows' => DB::table('class_record_students')->whereIn('id', $srcIds)->get(),
            'scores' => DB::table('class_record_scores')->whereIn('class_record_student_id', $srcIds)->get(),
        ]));
        $this->info("Backup written to s3://{$key}");

        DB::transaction(function () use ($plan, $to, $template, $student) {
            foreach ($plan as $p) {
                $src = $p['src'];
                $target = $p['target'];
                if (! $target) {
                    $id = DB::table('class_record_students')->insertGetId([
                        'class_record_quarter_id' => $src->class_record_quarter_id,
                        'student_id' => $to,
                        'family_name' => $template->family_name ?? mb_strtoupper($student->lastname),
                        'given_name' => $template->given_name ?? mb_strtoupper($student->firstname),
                        'middle_initial' => $template->middle_initial ?? null,
                        'sex' => $template->sex ?? 'F',
                        'sequence_number' => $src->sequence_number,
                        'is_active' => true,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } else {
                    $id = $target->id;
                    DB::table('class_record_students')->where('id', $id)->update(['is_active' => true]);
                }
                DB::table('class_record_scores')->where('class_record_student_id', $src->id)->whereNotNull('score')->update(['class_record_student_id' => $id]);
                DB::table('class_record_students')->where('id', $src->id)->update(['is_active' => false]);
                app(\App\Services\ClassRecord\ClassRecordRosterService::class)->resequence((int) $src->class_record_quarter_id);
            }
        });

        $this->info("Moved {$total} score(s) and deactivated ".count($plan)." source row(s).");

        return self::SUCCESS;
    }
}
