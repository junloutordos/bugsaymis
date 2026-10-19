<?php

namespace App\Console\Commands\ClassRecord;

use App\Services\ClassRecord\ClassRecordRosterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ResequenceStudents extends Command
{
    protected $signature = 'class-record:resequence-students
        {--apply : Write the new numbers (default is a dry run)}
        {--current-sy : Only rosters of the current school year}';

    protected $description = 'Re-number every class record roster\'s sequence_number alphabetically by family name, then given name (locked quarters included). Dry run unless --apply.';

    public function handle(ClassRecordRosterService $rosters): int
    {
        $apply = (bool) $this->option('apply');

        $query = DB::table('class_record_students as crs')
            ->where('crs.is_active', true)
            ->distinct();

        if ($this->option('current-sy')) {
            $query->join('class_record_quarters as q', 'q.id', '=', 'crs.class_record_quarter_id')
                ->join('class_records as cr', 'cr.id', '=', 'q.class_record_id')
                ->join('school_years as sy', 'sy.id', '=', 'cr.school_year_id')
                ->where('sy.is_current', true);
        }

        $quarterIds = $query->pluck('crs.class_record_quarter_id');

        if ($apply) {
            $key = 'backups/class-record-resequence-'.now()->format('Ymd-His').'.json';
            Storage::disk('s3')->put($key, json_encode(
                DB::table('class_record_students')
                    ->whereIn('class_record_quarter_id', $quarterIds)
                    ->where('is_active', true)
                    ->get(['id', 'class_record_quarter_id', 'sequence_number']),
            ));
            $this->info("Backup written to s3://{$key}");
        }

        $updated = 0;
        $rostersChanged = 0;

        foreach ($quarterIds as $quarterId) {
            if ($apply) {
                $n = DB::transaction(fn () => $rosters->resequence((int) $quarterId));
            } else {
                $n = $this->wouldChange((int) $quarterId);
            }

            if ($n > 0) {
                $rostersChanged++;
                $updated += $n;
            }
        }

        $this->info(($apply ? 'Resequenced' : 'Would resequence')." {$updated} row(s) in {$rostersChanged} of ".$quarterIds->count().' roster(s).');
        if (! $apply) {
            $this->line('Dry run — re-run with --apply to write.');
        }

        return self::SUCCESS;
    }

    private function wouldChange(int $quarterId): int
    {
        return DB::table('class_record_students')
            ->where('class_record_quarter_id', $quarterId)
            ->where('is_active', true)
            ->orderBy('family_name')->orderBy('given_name')->orderBy('middle_initial')->orderBy('id')
            ->pluck('sequence_number')
            ->filter(fn ($seq, $i) => (int) $seq !== $i + 1)
            ->count();
    }
}
