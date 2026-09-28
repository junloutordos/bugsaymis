<?php

namespace App\Console\Commands\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Console\Command;

/**
 * One-off data-integrity backfill for the 3 ALP approvals that verified a
 * signing PIN but never recorded a DigitalSignature before this feature
 * shipped: officer certification, activity approval, and report approval.
 * (AlpProgramCycle accreditation transitions are unaffected — that path has
 * called DigitalSignatureService::sign() since the ALP module's first
 * commit, so no cycle ever has a gap there.)
 *
 * Unlike the Service Request backfill precedent, no approval-snapshot
 * reconstruction is needed here — each affected table already stores its own
 * signer (certified_by / approved_by / reviewed_by) and timestamp
 * (certified_at / approved_at) directly on the row.
 *
 * All created rows are tagged metadata.backfilled = true so print views can
 * show the signature image without claiming a live PIN verification took
 * place.
 */
class BackfillAlpSignatures extends Command
{
    protected $signature = 'alp:backfill-signatures {--dry-run : Report what would be created without writing anything}';

    protected $description = 'Backfill missing DigitalSignature rows for historically-certified ALP officers, approved activities, and approved reports';

    public function handle(DigitalSignatureService $sigService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $this->backfillOfficers($sigService, $dryRun);
        $this->backfillActivities($sigService, $dryRun);
        $this->backfillReports($sigService, $dryRun);

        return self::SUCCESS;
    }

    private function backfillOfficers(DigitalSignatureService $sigService, bool $dryRun): void
    {
        $this->info('== Officer certification (registrar_certification) ==');

        $candidates = AlpOfficer::whereNotNull('certified_at')->whereNotNull('certified_by')->get(['id', 'position', 'alp_program_cycle_id', 'certified_by', 'certified_at']);
        $existingSignedIds = DigitalSignature::where('signable_type', AlpOfficer::class)->get()
            ->filter(fn ($s) => ($s->metadata['stage'] ?? null) === 'registrar_certification')
            ->pluck('signable_id')->unique();

        $missing = $candidates->whereNotIn('id', $existingSignedIds);
        $created = 0;
        $skipped = 0;

        foreach ($missing as $officer) {
            $signer = User::find($officer->certified_by);
            if (! $signer) {
                $skipped++;
                continue;
            }

            $this->line("  officer #{$officer->id} ({$officer->position}) -> {$signer->name} (user {$signer->id}), signed_at={$officer->certified_at}");

            if (! $dryRun) {
                $sigService->signHistorical(
                    signer: $signer,
                    signableType: AlpOfficer::class,
                    signableId: $officer->id,
                    documentTitle: "ALP Officer Certification - {$officer->position}",
                    contentToHash: AlpOfficer::class.$officer->id.'registrar_certification',
                    metadata: ['stage' => 'registrar_certification', 'backfilled' => true],
                    signedAt: $officer->certified_at,
                );
            }
            $created++;
        }

        $this->info("Officers: candidates missing signature = {$missing->count()}, backfilled = {$created}, skipped (signer not found) = {$skipped}");
    }

    private function backfillActivities(DigitalSignatureService $sigService, bool $dryRun): void
    {
        $this->info('== Activity approval (activity_approval) ==');

        $candidates = AlpActivity::where('status', 'approved')->whereNotNull('approved_at')->whereNotNull('approved_by')->get(['id', 'title', 'alp_program_cycle_id', 'approved_by', 'approved_at']);
        $existingSignedIds = DigitalSignature::where('signable_type', AlpActivity::class)->get()
            ->filter(fn ($s) => ($s->metadata['stage'] ?? null) === 'activity_approval')
            ->pluck('signable_id')->unique();

        $missing = $candidates->whereNotIn('id', $existingSignedIds);
        $created = 0;
        $skipped = 0;

        foreach ($missing as $activity) {
            $signer = User::find($activity->approved_by);
            if (! $signer) {
                $skipped++;
                continue;
            }

            $this->line("  activity #{$activity->id} ({$activity->title}) -> {$signer->name} (user {$signer->id}), signed_at={$activity->approved_at}");

            if (! $dryRun) {
                $sigService->signHistorical(
                    signer: $signer,
                    signableType: AlpActivity::class,
                    signableId: $activity->id,
                    documentTitle: "ALP Activity Approval - {$activity->title}",
                    contentToHash: AlpActivity::class.$activity->id.'activity_approval',
                    metadata: ['stage' => 'activity_approval', 'backfilled' => true],
                    signedAt: $activity->approved_at,
                );
            }
            $created++;
        }

        $this->info("Activities: candidates missing signature = {$missing->count()}, backfilled = {$created}, skipped (signer not found) = {$skipped}");
    }

    private function backfillReports(DigitalSignatureService $sigService, bool $dryRun): void
    {
        $this->info('== Report approval (report_review) ==');

        $candidates = AlpReport::where('status', 'approved')->whereNotNull('approved_at')->whereNotNull('reviewed_by')->get(['id', 'report_type', 'alp_program_cycle_id', 'reviewed_by', 'approved_at']);
        $existingSignedIds = DigitalSignature::where('signable_type', AlpReport::class)->get()
            ->filter(fn ($s) => ($s->metadata['stage'] ?? null) === 'report_review')
            ->pluck('signable_id')->unique();

        $missing = $candidates->whereNotIn('id', $existingSignedIds);
        $created = 0;
        $skipped = 0;

        foreach ($missing as $report) {
            $signer = User::find($report->reviewed_by);
            if (! $signer) {
                $skipped++;
                continue;
            }

            $this->line("  report #{$report->id} ({$report->report_type}) -> {$signer->name} (user {$signer->id}), signed_at={$report->approved_at}");

            if (! $dryRun) {
                $sigService->signHistorical(
                    signer: $signer,
                    signableType: AlpReport::class,
                    signableId: $report->id,
                    documentTitle: "ALP Report Approval - {$report->report_type}",
                    contentToHash: AlpReport::class.$report->id.'report_review',
                    metadata: ['stage' => 'report_review', 'backfilled' => true],
                    signedAt: $report->approved_at,
                );
            }
            $created++;
        }

        $this->info("Reports: candidates missing signature = {$missing->count()}, backfilled = {$created}, skipped (signer not found) = {$skipped}");
    }
}
