<?php

namespace App\Console\Commands;

use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmSigningService;
use Illuminate\Console\Command;

/**
 * One-off after the subject-teacher signing release: packets already submitted or checked have no teacher roster, so
 * their teachers could not find the sign request in the Approvals Inbox. This derives the roster for each, and with
 * --notify tells every teacher who still has to sign. Dry run by default; the roster is also derived lazily on first need.
 */
class ScmBackfillTeacherRosters extends Command
{
    protected $signature = 'scm:backfill-teacher-rosters {--apply : write the rosters (default is a dry run)} {--notify : also notify teachers (needs --apply)}';

    protected $description = 'Give submitted/checked SCM packets their subject-teacher roster (dry run unless --apply)';

    public function handle(ScmSigningService $signing): int
    {
        $packets = ScmPacket::with('section:id,levelid,sectionname')->whereIn('status', ['submitted', 'checked'])->whereNull('teacher_roster')
            ->orderBy('school_year_id')->orderBy('quarter')->orderBy('section_id')->get();

        $rows = [];
        foreach ($packets as $p) {
            if ($this->option('apply')) {
                $entries = $signing->teacherEntries($p);
                $this->option('notify') && $entries !== [] && $signing->notifyTeachers($p->fresh());
            } else {
                $entries = app(\App\Services\SCM\ScmDataCollector::class)->gradeTeachers($p);
            }
            $rows[] = [
                $p->id, 'G'.($p->section?->levelid ?? '?').' '.($p->section?->sectionname ?? $p->section_id), 'Q'.$p->quarter, $p->status,
                count($entries), count(array_filter($entries, fn ($e) => ($e['user_id'] ?? null) === null)),
            ];
        }

        $this->table(['id', 'section', 'quarter', 'status', 'teachers', 'unassigned'], $rows);
        $this->info($this->option('apply') ? count($rows).' packet(s) updated.' : 'Dry run — nothing changed. Re-run with --apply (and --notify).');

        return self::SUCCESS;
    }
}
