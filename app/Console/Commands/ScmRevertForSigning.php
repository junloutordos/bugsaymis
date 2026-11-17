<?php

namespace App\Console\Commands;

use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmSigningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off: packets submitted before digital signing existed carry no signatures. This returns every submitted or
 * checked (not locked, not released) packet to draft so the adviser can re-submit and sign it. Dry run by default;
 * --apply first writes the affected rows (with their frozen snapshots) to S3, then returns each packet to its adviser.
 */
class ScmRevertForSigning extends Command
{
    protected $signature = 'scm:revert-for-signing {--apply : actually revert (default is a dry run)} {--user= : audit-log user id (default: first Administrator)} {--except=* : packet id to leave alone (repeatable), e.g. one already signed}';

    protected $description = 'Return submitted/checked SCM packets to draft so they can be signed (dry run unless --apply)';

    public function handle(ScmSigningService $signing): int
    {
        $packets = ScmPacket::with('section:id,levelid,sectionname')->whereIn('status', ['submitted', 'checked'])->whereNull('released_at')
            ->whereNotIn('id', array_map('intval', (array) $this->option('except')))
            ->orderBy('school_year_id')->orderBy('quarter')->orderBy('section_id')->get();

        $this->table(['id', 'section', 'quarter', 'status', 'submitted_at'], $packets->map(fn ($p) => [
            $p->id, 'G'.($p->section?->levelid ?? '?').' '.($p->section?->sectionname ?? $p->section_id), $p->quarter, $p->status, $p->submitted_at,
        ])->all());
        $this->info($packets->count().' packet(s) would be returned to draft.');

        if (! $this->option('apply') || $packets->isEmpty()) {
            $this->line($this->option('apply') ? 'Nothing to do.' : 'Dry run — nothing changed. Re-run with --apply.');

            return self::SUCCESS;
        }

        $actor = $this->option('user')
            ? User::find((int) $this->option('user'))
            : User::whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))->orderBy('id')->first();
        if (! $actor) {
            $this->error('No audit-log user found; pass --user=<id>.');

            return self::FAILURE;
        }

        $key = 'backups/scm-revert-for-signing-'.now()->format('Ymd-His').'.json';
        Storage::disk('s3')->put($key, json_encode($packets->map->getAttributes()->all()));
        $this->info("Backed up to s3://{$key}");

        foreach ($packets as $p) {
            $signing->returnToAdviser($p, $actor, 'Returned so the packet can be signed digitally (PIN and signature are now required).');
            $this->line("Returned packet {$p->id}");
        }

        return self::SUCCESS;
    }
}
