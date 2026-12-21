<?php

namespace App\Console\Commands;

use App\Services\FacultyLoading\CommitteeRosterService;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use App\Support\NameCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CommitteesFixNameCase extends Command
{
    protected $signature = 'committees:fix-name-case {--apply : Save the changes (default is a dry run)}';

    protected $description = 'Put committee names (and sub-committee names) into Title Case, keeping acronyms';

    public function handle(CommitteeRosterService $roster, CommitteeIpcrSyncService $ipcrSync): int
    {
        $changes = [];
        $lowered = [];

        foreach (DB::table('committees')->orderBy('id')->get(['id', 'name', 'parent_committee_id']) as $row) {
            $after = NameCase::committee($row->name);
            if ($after === null || $after === $row->name) {
                continue;
            }
            $changes[] = ['id' => $row->id, 'sub' => $row->parent_committee_id !== null, 'before' => $row->name, 'after' => $after];

            // Words that were lower-cased: the list to check for acronyms that are missing from config('committees.name_acronyms').
            foreach (preg_split('/[\s\-\/(),&:]+/u', $row->name, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $core = trim($word, '.\'"');
                if ($core !== '' && ! str_contains($after, $word) && mb_strtoupper($core) === $core) {
                    $lowered[$core] = ($lowered[$core] ?? 0) + 1;
                }
            }
        }
        ksort($lowered);

        $apply = (bool) $this->option('apply');
        $report = ['mode' => $apply ? 'apply' : 'dry', 'total' => DB::table('committees')->count(), 'changed' => count($changes), 'lowercased_words' => $lowered, 'changes' => $changes];
        $key = 'backups/committee-name-case-'.($apply ? 'apply' : 'dry').'-'.date('Ymd-His').'.json';
        Storage::disk('s3')->put($key, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        if ($apply) {
            DB::transaction(function () use ($changes) {
                foreach ($changes as $c) {
                    DB::table('committees')->where('id', $c['id'])->update(['name' => $c['after'], 'updated_at' => now()]);
                }
            });
        }

        // Seats keep their own copy of the name (and a load line "Name (role)"): bring them in line, then re-sync IPCR labels.
        $seats = 0;
        if ($apply) {
            foreach (DB::table('committees')->orderBy('id')->get(['id', 'name']) as $c) {
                $n = $roster->refreshNameCopies($c->id, $c->name);
                if ($n > 0) {
                    $seats += $n;
                    $ipcrSync->syncForCommittee($c->id);
                }
            }
        }

        $this->line(json_encode([
            'mode' => $report['mode'], 'total' => $report['total'], 'changed' => $report['changed'],
            'subs' => count(array_filter($changes, fn ($c) => $c['sub'])), 'seats_refreshed' => $seats, 'report' => $key,
        ]));

        return self::SUCCESS;
    }
}
