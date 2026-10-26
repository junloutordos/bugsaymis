<?php

namespace App\Console\Commands\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Services\HomeroomAttendance\AdmissionSlipSigningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BackfillAdmissionSlipSigners extends Command
{
    protected $signature = 'admission-slips:backfill-signers
        {--apply : Write the changes (default is a dry run)}
        {--roles=registrar : Comma-separated roles to queue for signing: registrar,health,guidance,adviser,teacher — or "all"}
        {--slip=* : Only these slip ids}';

    protected $description = 'Queue Class Admission Slips issued before digital signing existed (signer_ids = NULL) for signature, so the Registrar can sign them from For Signatures. Dry run unless --apply.';

    private const ROLES = ['registrar', 'health', 'guidance', 'adviser', 'teacher'];

    public function handle(AdmissionSlipSigningService $signing): int
    {
        $roles = $this->option('roles') === 'all'
            ? self::ROLES
            : array_values(array_filter(array_map('trim', explode(',', (string) $this->option('roles')))));
        if ($roles === [] || array_diff($roles, self::ROLES)) {
            $this->error('--roles must be "all" or a list of: '.implode(', ', self::ROLES));

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $changes = [];

        $slips = AdmissionSlip::whereNull('signer_ids')
            ->when($this->option('slip'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('id')->get();

        foreach ($slips as $slip) {
            $resolved = $signing->resolveSigners($slip->adviser_id ? (int) $slip->adviser_id : null, $slip->subjects_snapshot ?? []);

            $signers = collect($resolved)->map(function (array $entry) use ($roles) {
                $kept = array_values(array_intersect($entry['roles'], $roles));

                return $kept === [] ? null : [
                    'user_id' => $entry['user_id'],
                    'roles' => $kept,
                    'subjects' => in_array('teacher', $kept, true) ? $entry['subjects'] : [],
                ];
            })->filter()->values()->all();

            if ($signers === []) {
                $this->warn("Slip #{$slip->id}: no one to queue (is the office head set under Data Management → Offices?)");

                continue;
            }

            $changes[] = ['slip' => $slip, 'signers' => $signers];
            $this->line("Slip #{$slip->id}: ".collect($signers)->map(fn ($s) => $s['user_id'].' ('.implode('/', $s['roles']).')')->implode(', '));
        }

        $this->info(count($changes).' slip(s) '.($apply ? 'to update.' : 'would be queued (dry run — pass --apply).'));

        if (! $apply || $changes === []) {
            return self::SUCCESS;
        }

        $key = 'backups/admission-slip-signers-'.now()->format('Ymd-His').'.json';
        Storage::disk('s3')->put($key, json_encode(array_map(fn ($c) => [
            'id' => $c['slip']->id,
            'signers' => $c['slip']->signers,
            'signer_ids' => $c['slip']->signer_ids,
            'notified_user_ids' => $c['slip']->notified_user_ids,
        ], $changes)));
        $this->info("Backup written to s3://{$key}");

        $userIds = [];
        DB::transaction(function () use ($changes, &$userIds) {
            foreach ($changes as $c) {
                $ids = array_column($c['signers'], 'user_id');
                $userIds = array_merge($userIds, $ids);
                // Signers must also be able to open/print the slip (AdmissionSlipController::assertCanView).
                $c['slip']->update([
                    'signers' => $c['signers'],
                    'signer_ids' => $ids,
                    'notified_user_ids' => array_values(array_unique(array_merge($c['slip']->notified_user_ids ?? [], $ids))),
                ]);
            }
        });

        $signing->forgetCaches(array_unique($userIds));
        $this->info(count($changes).' slip(s) queued for signature.');

        return self::SUCCESS;
    }
}
