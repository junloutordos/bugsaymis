<?php

namespace App\Console\Commands;

use App\Enums\ApprovalStep;
use App\Models\ApprovalSnapshot;
use App\Models\DigitalSignature;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Console\Command;

/**
 * One-off data-integrity backfill for Service Requests approved before the
 * DC/FAD in-app approval dashboards were wired to collect a signing PIN
 * (fixed 2026-09-16). Affected requests were approved successfully but never
 * got a DigitalSignature row because performSign() silently failed for
 * PIN-enabled approvers.
 *
 * DC stage: attributed to the real approver recovered from approval_snapshots
 * (step=division_chief), using that user's own stored signature image.
 * FAD stage: attributed to the "FAD PSHS-CRC" account (user 120) — the only
 * account with both a signature PIN and a stored signature image among users
 * who can pass the FAD-approval gate, and the one with zero prior signature
 * records anywhere, matching this bug's exact failure mode. No per-record
 * approver identity exists for the FAD stage (fadAction() never wrote an
 * approval snapshot), so this is the best-supported attribution available,
 * not a verified one.
 *
 * All created rows are tagged metadata.backfilled = true so print views can
 * show the signature image without claiming live PIN verification.
 */
class BackfillServiceRequestSignatures extends Command
{
    protected $signature = 'service-requests:backfill-signatures {--dry-run : Report what would be created without writing anything}';

    protected $description = 'Backfill missing dc_approval/fad_approval DigitalSignature rows for historically-approved Service Requests';

    private const FAD_ACCOUNT_ID = 120;

    /**
     * PIN-based digital signing didn't exist before this date (commit
     * a780a93a). Requests approved earlier never had signing attempted at
     * all, so a missing signature there isn't this bug — only requests
     * touched after this date are attributed to the FAD account.
     */
    private const FEATURE_LAUNCH_DATE = '2026-05-14';

    public function handle(DigitalSignatureService $sigService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->backfillDcApproval($sigService, $dryRun);
        $this->backfillFadApproval($sigService, $dryRun);

        return self::SUCCESS;
    }

    private function backfillDcApproval(DigitalSignatureService $sigService, bool $dryRun): void
    {
        $this->info('== DC approval stage ==');

        $candidates = ServiceRequest::whereIn('status', ['Approved', 'FAD Approved', 'FAD Declined'])->get(['id']);
        $existingSignedIds = DigitalSignature::where('signable_type', ServiceRequest::class)
            ->get()
            ->filter(fn ($s) => ($s->metadata['stage'] ?? null) === 'dc_approval')
            ->pluck('signable_id')
            ->unique();

        $missingIds = $candidates->pluck('id')->diff($existingSignedIds);

        $created = 0;
        $skippedNoSnapshot = 0;
        $skippedNoSignatureImage = 0;

        foreach ($missingIds as $id) {
            $snapshot = ApprovalSnapshot::where('approvable_type', ServiceRequest::class)
                ->where('approvable_id', $id)
                ->where('step', ApprovalStep::REQ_DIVISION_CHIEF)
                ->first();

            if (! $snapshot || ! $snapshot->user_id) {
                $skippedNoSnapshot++;
                continue;
            }

            $signer = User::find($snapshot->user_id);
            if (! $signer || empty($signer->electronic_signature)) {
                $skippedNoSignatureImage++;
                continue;
            }

            $this->line("  #{$id}: dc_approval -> {$signer->name} (user {$signer->id}), signed_at={$snapshot->signed_at}");

            if (! $dryRun) {
                $sigService->signHistorical(
                    signer: $signer,
                    signableType: ServiceRequest::class,
                    signableId: $id,
                    documentTitle: "Service Request #{$id}",
                    contentToHash: ServiceRequest::class . $id . 'dc_approval',
                    metadata: ['stage' => 'dc_approval', 'backfilled' => true],
                    signedAt: $snapshot->signed_at,
                );
            }
            $created++;
        }

        $this->info("DC: candidates missing signature = {$missingIds->count()}, backfilled = {$created}, skipped (no approval snapshot) = {$skippedNoSnapshot}, skipped (signer has no signature image) = {$skippedNoSignatureImage}");
    }

    private function backfillFadApproval(DigitalSignatureService $sigService, bool $dryRun): void
    {
        $this->info('== FAD approval stage ==');

        $fadSigner = User::find(self::FAD_ACCOUNT_ID);
        if (! $fadSigner || empty($fadSigner->electronic_signature)) {
            $this->error('FAD account (id ' . self::FAD_ACCOUNT_ID . ') not found or has no stored signature image — aborting FAD backfill.');
            return;
        }

        $candidates = ServiceRequest::where('status', 'FAD Approved')
            ->where('updated_at', '>=', self::FEATURE_LAUNCH_DATE)
            ->get(['id', 'updated_at']);
        $existingSignedIds = DigitalSignature::where('signable_type', ServiceRequest::class)
            ->get()
            ->filter(fn ($s) => ($s->metadata['stage'] ?? null) === 'fad_approval')
            ->pluck('signable_id')
            ->unique();

        $missing = $candidates->whereNotIn('id', $existingSignedIds);

        $created = 0;

        foreach ($missing as $serviceRequest) {
            $this->line("  #{$serviceRequest->id}: fad_approval -> {$fadSigner->name} (user {$fadSigner->id}), signed_at≈{$serviceRequest->updated_at}");

            if (! $dryRun) {
                $sigService->signHistorical(
                    signer: $fadSigner,
                    signableType: ServiceRequest::class,
                    signableId: $serviceRequest->id,
                    documentTitle: "Service Request #{$serviceRequest->id}",
                    contentToHash: ServiceRequest::class . $serviceRequest->id . 'fad_approval',
                    metadata: ['stage' => 'fad_approval', 'backfilled' => true],
                    signedAt: $serviceRequest->updated_at,
                );
            }
            $created++;
        }

        $this->info("FAD: candidates missing signature = {$missing->count()}, backfilled = {$created}");
    }
}
