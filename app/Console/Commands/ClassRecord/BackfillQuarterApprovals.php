<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\ClassRecordSignoffService;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillQuarterApprovals extends Command
{
    protected $signature = 'class-records:backfill-quarter-approvals {--dry-run : Report what would be created without writing}';

    protected $description = 'Carry each current-school-year class record that is still "submitted" over to the per-quarter approval flow as a Quarter 1 submission at the stage it is currently in. Idempotent.';

    public function handle(ClassRecordSignoffService $signoff, QuarterApprovalService $approvals): int
    {
        $dry = (bool) $this->option('dry-run');
        $schoolYear = SchoolYear::where('is_current', true)->first();
        if (! $schoolYear) {
            $this->error('No current school year found.');

            return self::FAILURE;
        }

        $counts = [Approval::STATUS_AWAITING_AUH => 0, Approval::STATUS_AWAITING_ACIDAA => 0, Approval::STATUS_AWAITING_CID => 0];
        $skipped = 0;

        ClassRecord::where('status', 'submitted')->where('school_year_id', $schoolYear->id)->orderBy('id')
            ->chunkById(100, function ($records) use ($signoff, $approvals, $dry, &$counts, &$skipped) {
                foreach ($records as $record) {
                    if (Approval::where('class_record_id', $record->id)->where('quarter', 1)->where('type', Approval::TYPE_SUBMISSION)->exists()) {
                        $skipped++;

                        continue;
                    }

                    $status = match ($signoff->stage($record)) {
                        'awaiting_acidaa' => Approval::STATUS_AWAITING_ACIDAA,
                        'awaiting_cid' => Approval::STATUS_AWAITING_CID,
                        default => Approval::STATUS_AWAITING_AUH,
                    };
                    $counts[$status]++;
                    if ($dry) {
                        continue;
                    }

                    DB::transaction(function () use ($record, $status, $approvals) {
                        $route = $approvals->resolveRoute($record);
                        $quarter = ClassRecordQuarter::firstOrCreate(
                            ['class_record_id' => $record->id, 'quarter' => 1],
                            ['is_locked' => false],
                        );
                        Approval::create([
                            'class_record_id' => $record->id,
                            'class_record_quarter_id' => $quarter->id,
                            'quarter' => 1,
                            'type' => Approval::TYPE_SUBMISSION,
                            'cycle' => 1,
                            'status' => $status,
                            'requested_by_id' => $record->teacher_id,
                            'requested_at' => $record->submitted_at ?? $record->updated_at,
                            'auh_user_id' => $record->auh_checked_by_id ?? $route['auh_user_id'],
                            'acidaa_user_id' => $record->acidaa_checked_by_id ?? $route['acidaa_user_id'],
                            'auh_by_id' => $record->auh_checked_by_id,
                            'auh_at' => $record->auh_checked_at,
                            'acidaa_by_id' => $record->acidaa_checked_by_id,
                            'acidaa_at' => $record->acidaa_checked_at,
                            'content_hash' => $approvals->contentHash($record, 1),
                            'legacy_record_signoff' => true,
                        ]);
                        $quarter->update(['is_locked' => true, 'locked_at' => now()]);
                    });
                }
            });

        $this->info($dry ? 'DRY RUN — nothing written.' : 'Backfill complete.');
        $this->table(['stage', 'records'], collect($counts)->map(fn ($n, $s) => [$s, $n])->values()->all());
        $this->line("Already backfilled (skipped): {$skipped}");

        return self::SUCCESS;
    }
}
