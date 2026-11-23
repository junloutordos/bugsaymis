<?php

namespace App\Console\Commands;

use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmSigningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off after the subject-teacher signing release: packets already submitted or checked have no teacher roster, so
 * their teachers could not find the sign request in the Approvals Inbox. This derives the roster for each, and with
 * --notify tells every teacher who still has to sign. It also patches the subject teachers into the frozen Report on Low
 * Grade entries (so the signature a teacher gives prints there); the original snapshots are backed up to S3 first.
 * Dry run by default; the roster is also derived lazily on first need.
 */
class ScmBackfillTeacherRosters extends Command
{
    protected $signature = 'scm:backfill-teacher-rosters {--apply : write the rosters (default is a dry run)} {--notify : also notify teachers (needs --apply)}';

    protected $description = 'Give submitted/checked SCM packets their subject-teacher roster (dry run unless --apply)';

    public function handle(ScmSigningService $signing): int
    {
        $apply = (bool) $this->option('apply');
        $packets = ScmPacket::with('section:id,levelid,sectionname')->whereIn('status', ['submitted', 'checked'])->whereNull('released_at')
            ->orderBy('school_year_id')->orderBy('quarter')->orderBy('section_id')->get();

        $patches = [];
        foreach ($packets as $p) {
            $patches[$p->id] = $this->lowGradePatch($p);
        }
        $needsRoster = $packets->filter(fn ($p) => $p->teacher_roster === null);
        $needsPatch = $packets->filter(fn ($p) => $patches[$p->id] !== []);

        if ($apply && $needsPatch->isNotEmpty()) {
            $key = 'backups/scm-low-grade-teachers-'.now()->format('Ymd-His').'.json';
            Storage::disk('s3')->put($key, json_encode($needsPatch->map(fn ($p) => ['id' => $p->id, 'snapshot' => $p->snapshot])->values()->all()));
            $this->info("Snapshots backed up to s3://{$key}");
        }

        $rows = [];
        foreach ($packets as $p) {
            $entries = $p->teacher_roster;
            if ($needsRoster->contains('id', $p->id)) {
                if ($apply) {
                    $entries = $signing->teacherEntries($p);
                    $this->option('notify') && $entries !== [] && $signing->notifyTeachers($p->fresh());
                } else {
                    $entries = app(\App\Services\SCM\ScmDataCollector::class)->gradeTeachers($p);
                }
            }
            if ($apply && $patches[$p->id] !== []) {
                $snapshot = $p->snapshot;
                foreach ($snapshot['documents']['low_grade_report']['entries'] as $i => $en) {
                    $teachers = $patches[$p->id]["{$en['student_id']}|{$en['subject_key']}"] ?? null;
                    $teachers !== null && $snapshot['documents']['low_grade_report']['entries'][$i]['teachers'] = $teachers;
                }
                ScmPacket::whereKey($p->id)->update(['snapshot' => json_encode($snapshot)]);
            }
            $rows[] = [
                $p->id, 'G'.($p->section?->levelid ?? '?').' '.($p->section?->sectionname ?? $p->section_id), 'Q'.$p->quarter, $p->status,
                $needsRoster->contains('id', $p->id) ? 'derive '.count($entries ?? []) : 'has roster',
                count($patches[$p->id]).' low-grade entr'.(count($patches[$p->id]) === 1 ? 'y' : 'ies'),
            ];
        }

        $this->table(['id', 'section', 'quarter', 'status', 'teacher roster', 'low-grade teachers to add'], $rows);
        $this->info($apply ? count($rows).' packet(s) checked; '.$needsPatch->count().' snapshot(s) patched.' : 'Dry run — nothing changed. Re-run with --apply (and --notify).');

        return self::SUCCESS;
    }

    /**
     * Teachers for each frozen Report on Low Grade entry that lacks them, from the class records the grades come from.
     *
     * @return array<string, list<array{id:int,name:string}>> "student_id|subject_key" => teachers; empty when nothing is missing
     */
    private function lowGradePatch(ScmPacket $p): array
    {
        $entries = $p->snapshot['documents']['low_grade_report']['entries'] ?? [];
        if (! array_filter($entries, fn ($e) => ! array_key_exists('teachers', $e))) {
            return [];
        }

        try {
            $data = app(\App\Services\SCM\ScmDataCollector::class)->collect($p);
        } catch (\Throwable) {
            return [];
        }
        $byStudent = collect($data['students'])->keyBy('id');
        $out = [];
        foreach ($entries as $e) {
            if (array_key_exists('teachers', $e)) {
                continue;
            }
            $out["{$e['student_id']}|{$e['subject_key']}"] = $byStudent->get($e['student_id'])['low_details'][$e['subject_key']]['teachers'] ?? [];
        }

        return $out;
    }
}
