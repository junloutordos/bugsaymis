<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Services\DocumentTracking\DocumentDriveAccess;
use Illuminate\Console\Command;

/**
 * One-off backfill: give reader access on Drive files to everyone already routed an external document.
 * Dry run by default; legacy DTRAK imports are skipped (their links are owned by other people).
 */
class GrantDtsDriveAccess extends Command
{
    protected $signature = 'dts:grant-drive-access {--apply : Actually share the files} {--document= : Limit to one document id}';

    protected $description = 'Share external Document Tracking Drive files with the employees they were routed to';

    public function handle(DocumentDriveAccess $access): int
    {
        $apply = (bool) $this->option('apply');
        $pairs = 0;
        $files = 0;
        $failed = 0;

        Document::where('origin_type', 'external')
            ->whereNull('legacy_route_id')
            ->when($this->option('document'), fn($q, $id) => $q->where('id', $id))
            ->whereHas('attachments', fn($q) => $q->whereNotNull('gdrive_file_id'))
            ->with('routings.receiver')
            ->chunkById(100, function ($docs) use ($access, $apply, &$pairs, &$files, &$failed) {
                foreach ($docs as $doc) {
                    $receivers = $doc->routings
                        ->filter(fn(DocumentRouting $r) => $r->receiver && $r->receiver->status !== 'inactive')
                        ->pluck('receiver')->unique('id');

                    foreach ($receivers as $user) {
                        $n = $access->shareableFor($doc, $user)->count();
                        if ($n === 0) {
                            continue;
                        }
                        $pairs++;
                        $files += $n;
                        if (! $apply) {
                            continue;
                        }
                        try {
                            $access->grant($doc, $user);
                        } catch (\Throwable $e) {
                            $failed++;
                            $this->warn("{$doc->tracking_no} → {$user->email}: {$e->getMessage()}");
                        }
                    }
                }
            });

        $this->info(($apply ? 'Shared' : 'Would share') . " {$files} file(s) across {$pairs} document/recipient pair(s)." . ($failed ? " {$failed} failed." : ''));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
