<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\ClassRecordRosterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ReconcileSectionTransfers extends Command
{
    protected $signature = 'class-records:reconcile-transfers
        {--apply : Deactivate the stale rows (default is a dry run)}
        {--include-scored : Also deactivate unlocked rows that already have scores}
        {--include-locked= : Comma-separated class_record_students ids in locked quarters to deactivate}
        {--student= : Limit to one students.id}';

    protected $description = 'Deactivate class-record roster rows left behind in a student\'s old section after a section transfer. Scores are kept; nothing is deleted.';

    public function handle(ClassRecordRosterService $roster): int
    {
        $schoolYear = SchoolYear::where('is_current', true)->first();
        if (! $schoolYear) {
            $this->error('No current school year found.');

            return self::FAILURE;
        }

        $locked = collect(explode(',', (string) $this->option('include-locked')))->filter()->map(fn ($v) => (int) $v)->all();

        $rows = $roster->staleRowsQuery($schoolYear->id, $this->option('student') ? (int) $this->option('student') : null)
            ->leftJoin('sections as es', 'es.id', '=', 'se.section_id')
            ->orderBy('crs.student_id')->orderBy('cr.id')->orderBy('crq.quarter')
            ->get([
                'crs.id', 'crs.student_id', 'cr.id as record_id', 'crq.quarter', 'crq.is_locked',
                'sec.sectionname as row_section', 'es.sectionname as enrolled_section',
                DB::raw('(select count(*) from class_record_scores sc where sc.class_record_student_id = crs.id and sc.score is not null) as scores'),
            ]);

        $apply = (bool) $this->option('apply');
        $toDeactivate = [];

        foreach ($rows as $row) {
            $action = match (true) {
                (bool) $row->is_locked && in_array((int) $row->id, $locked, true) => 'DEACTIVATE (locked, named)',
                (bool) $row->is_locked => 'SKIP locked quarter',
                $row->scores > 0 && ! $this->option('include-scored') => 'SKIP has scores',
                default => 'DEACTIVATE',
            };
            if (str_starts_with($action, 'DEACTIVATE')) {
                $toDeactivate[] = $row;
            }
            $this->line(sprintf(
                'S%d C%d R%d Q%d %s>%s scores=%d  %s',
                $row->student_id, $row->id, $row->record_id, $row->quarter,
                $row->row_section, $row->enrolled_section, $row->scores, $action,
            ));
        }

        $this->info(sprintf('%d stale row(s), %d to deactivate%s.', $rows->count(), count($toDeactivate), $apply ? '' : ' (dry run — pass --apply)'));

        if (! $apply || $toDeactivate === []) {
            return self::SUCCESS;
        }

        // Backup first: the ids + their scores, so any row can be restored by hand.
        $ids = array_map(fn ($r) => $r->id, $toDeactivate);
        $backup = [
            'taken_at' => now()->toIso8601String(),
            'rows' => DB::table('class_record_students')->whereIn('id', $ids)->get(),
            'scores' => DB::table('class_record_scores')->whereIn('class_record_student_id', $ids)->get(),
        ];
        $key = 'backups/class-record-transfer-reconcile-'.now()->format('Ymd-His').'.json';
        Storage::disk('s3')->put($key, json_encode($backup));
        $this->info("Backup written to s3://{$key}");

        $done = DB::table('class_record_students')->whereIn('id', $ids)->update(['is_active' => false]);
        $this->info("Deactivated {$done} row(s).");

        return self::SUCCESS;
    }
}
