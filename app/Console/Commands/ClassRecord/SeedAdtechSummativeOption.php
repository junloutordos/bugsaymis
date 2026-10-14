<?php

namespace App\Console\Commands\ClassRecord;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SeedAdtechSummativeOption extends Command
{
    private const SOURCE_NAME = 'Option 3: Science/Chemistry Standard';

    private const TARGET_NAME = 'AdTech 1&2';

    private const SUBJECT_CODES = ['AT1-G7', 'AT2-G8'];

    protected $signature = 'class-records:seed-adtech-summative {--dry-run : Report what would change without writing}';

    protected $description = 'Duplicate the Science/Chemistry Standard grading option as "AdTech 1&2" (Alternative Assessments relabelled Summative Assessments, code SA) and repoint the AdTech 1/2 class records, quarters and assessments to it. Idempotent.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $source = DB::table('grading_options')->where('name', self::SOURCE_NAME)->first();
        if (! $source) {
            $this->error('Source option not found: '.self::SOURCE_NAME);

            return self::FAILURE;
        }

        $subjectIds = DB::table('subjects')->whereIn('code', self::SUBJECT_CODES)->pluck('id');
        $recordIds = DB::table('class_records')->whereIn('subject_id', $subjectIds)->pluck('id');

        $sourceCats = DB::table('grading_categories')->where('grading_option_id', $source->id)->orderBy('sort_order')->get();
        $target = DB::table('grading_options')->where('name', self::TARGET_NAME)->first();

        $this->line(sprintf('Subjects: %d · class records: %d · source categories: %d · target %s',
            $subjectIds->count(), $recordIds->count(), $sourceCats->count(), $target ? "exists (#{$target->id})" : 'will be created'));

        if ($dry) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($source, $sourceCats, $target, $recordIds) {
            if (! $target) {
                $row = (array) $source;
                unset($row['id']);
                $row['name'] = self::TARGET_NAME;
                $row['created_at'] = $row['updated_at'] = now();
                $targetId = DB::table('grading_options')->insertGetId($row);

                foreach ($sourceCats as $cat) {
                    $c = (array) $cat;
                    unset($c['id']);
                    $c['grading_option_id'] = $targetId;
                    if ($c['code'] === 'AA') {
                        $c['name'] = 'Summative Assessments';
                        $c['code'] = 'SA';
                    }
                    $c['created_at'] = $c['updated_at'] = now();
                    DB::table('grading_categories')->insert($c);
                }
            } else {
                $targetId = $target->id;
            }

            $targetCats = DB::table('grading_categories')->where('grading_option_id', $targetId)->get();
            $map = [];
            foreach ($sourceCats as $cat) {
                $code = $cat->code === 'AA' ? 'SA' : $cat->code;
                $new = $targetCats->firstWhere('code', $code);
                if ($new) {
                    $map[$cat->id] = $new->id;
                }
            }

            $quarterIds = DB::table('class_record_quarters')->whereIn('class_record_id', $recordIds)->pluck('id');

            foreach ($map as $oldCatId => $newCatId) {
                DB::table('class_record_assessments')
                    ->whereIn('class_record_quarter_id', $quarterIds)
                    ->where('grading_category_id', $oldCatId)
                    ->update(['grading_category_id' => $newCatId]);
            }

            DB::table('class_record_quarters')->whereIn('id', $quarterIds)
                ->where('grading_option_id', $source->id)->update(['grading_option_id' => $targetId]);
            DB::table('class_records')->whereIn('id', $recordIds)
                ->where('grading_option_id', $source->id)->update(['grading_option_id' => $targetId]);

            $this->info("Option #{$targetId} ready; repointed {$recordIds->count()} class records.");
        });

        return self::SUCCESS;
    }
}
