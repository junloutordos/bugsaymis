<?php

namespace App\Console\Commands;

use App\Support\NameCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class UppercaseStudentNames extends Command
{
    protected $signature = 'students:uppercase-names {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Uppercase student names in students and the tables that copy them (parents/guardians untouched)';

    /** table => [columns]. Only student name columns; parent/guardian columns are never listed. */
    private const TARGETS = [
        'students'                  => ['lastname', 'firstname', 'middlename'],
        'enrollment_applications'   => ['lastname', 'firstname', 'middlename'],
        'class_record_students'     => ['family_name', 'given_name', 'middle_initial'],
        'library_attendances'       => ['student_name'],
        'research_advisory_members' => ['student_name'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY mode — writing changes.' : 'DRY RUN — no changes will be written.');

        $rows = [];
        foreach (self::TARGETS as $table => $columns) {
            $changed = 0;
            $samples = [];

            DB::table($table)->select(['id', ...$columns])->orderBy('id')->chunkById(500, function ($chunk) use ($table, $columns, $apply, &$changed, &$samples) {
                foreach ($chunk as $row) {
                    $updates = [];
                    foreach ($columns as $col) {
                        $new = NameCase::upper($row->$col);
                        if ($new !== null && $new !== $row->$col) {
                            $updates[$col] = $new;
                        }
                    }
                    if ($updates === []) {
                        continue;
                    }
                    $changed++;
                    if (count($samples) < 3) {
                        $samples[] = "#{$row->id}: " . json_encode(array_intersect_key((array) $row, $updates), JSON_UNESCAPED_UNICODE)
                            . ' → ' . json_encode($updates, JSON_UNESCAPED_UNICODE);
                    }
                    if ($apply) {
                        DB::table($table)->where('id', $row->id)->update($updates);
                    }
                }
            });

            $rows[] = [$table, $changed];
            foreach ($samples as $s) {
                $this->line("  {$table} {$s}");
            }
        }

        $this->table(['Table', $apply ? 'Rows updated' : 'Rows to update'], $rows);

        return self::SUCCESS;
    }
}
