<?php

namespace App\Console\Commands;

use App\Models\ITJobRequest;
use Illuminate\Console\Command;

class BackfillItjrFormFields extends Command
{
    protected $signature = 'itjr:backfill-form-fields {--dry-run : Report counts without writing}';
    protected $description = 'Backfill repair_location, recommendation_categories, and completion_status on existing IT Job Requests to match the official ITJR paper form checkboxes';

    private const DIRECT_MATCH_CATEGORIES = [
        'Hardware Repair',
        'Hardware Installation',
        'Network Connection',
        'Preventive Maintenance',
        'Software Development',
        'Software Modification',
        'Software Installation',
    ];

    private const COMPLETED_STATUSES = ['Acted by MIS', 'Request Completed'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $repairLocationCount = ITJobRequest::whereNull('repair_location')->count();
        $recommendationCount = ITJobRequest::whereNull('recommendation_categories')->count();
        $completionCount = ITJobRequest::whereNull('completion_status')
            ->whereIn('status', self::COMPLETED_STATUSES)
            ->count();

        $this->info("repair_location: {$repairLocationCount} row(s) to set to 'in_campus'");
        $this->info("recommendation_categories: {$recommendationCount} row(s) to map from category");
        $this->info("completion_status: {$completionCount} row(s) to set to 'completed_functional'");

        if ($dryRun) {
            $this->info('Dry run — no changes written.');
            return 0;
        }

        ITJobRequest::whereNull('repair_location')->update(['repair_location' => 'in_campus']);

        $directMatched = 0;
        $othersRepair = 0;

        ITJobRequest::whereNull('recommendation_categories')
            ->select(['id', 'category'])
            ->chunkById(200, function ($rows) use (&$directMatched, &$othersRepair) {
                foreach ($rows as $row) {
                    $matched = in_array($row->category, self::DIRECT_MATCH_CATEGORIES, true);
                    $row->update([
                        'recommendation_categories' => [$matched ? $row->category : 'Others, Repair'],
                    ]);
                    $matched ? $directMatched++ : $othersRepair++;
                }
            });

        $completedUpdated = ITJobRequest::whereNull('completion_status')
            ->whereIn('status', self::COMPLETED_STATUSES)
            ->update(['completion_status' => 'completed_functional']);

        $this->info("Backfilled repair_location for {$repairLocationCount} row(s).");
        $this->info("Backfilled recommendation_categories: {$directMatched} direct match, {$othersRepair} 'Others, Repair'.");
        $this->info("Backfilled completion_status for {$completedUpdated} row(s).");

        return 0;
    }
}
