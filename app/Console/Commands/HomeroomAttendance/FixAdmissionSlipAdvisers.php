<?php

namespace App\Console\Commands\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FixAdmissionSlipAdvisers extends Command
{
    protected $signature = 'admission-slips:fix-advisers {--apply : Write the corrections (default is a dry run)}';

    protected $description = 'Re-resolve each Class Admission Slip\'s Homeroom Adviser from the section\'s own adviser (slips issued before the fix stored the grade coordinator). Dry run unless --apply.';

    public function handle(AdvisoryScheduleScopeService $scope): int
    {
        $apply = (bool) $this->option('apply');
        $changes = [];

        foreach (DB::table('class_admission_slips')->orderBy('id')->get() as $slip) {
            $termId = AcademicTerm::whereDate('start_date', '<=', $slip->infraction_date)
                ->whereDate('end_date', '>=', $slip->infraction_date)->value('id')
                ?? AcademicTerm::where('is_current', true)->value('id');
            if (! $termId) {
                continue;
            }

            $adviserId = $scope->sectionAdviserUserIdsBySection((int) $termId, [$slip->section_id])->get((int) $slip->section_id);
            if (! $adviserId || (int) $adviserId === (int) $slip->adviser_id) {
                continue;
            }

            $notified = collect(json_decode($slip->notified_user_ids ?? '[]', true))->push($adviserId)->unique()->values()->all();
            $changes[] = ['slip' => $slip, 'adviser_id' => (int) $adviserId, 'notified' => $notified];
            $this->line("Slip #{$slip->id} (section {$slip->section_id}): adviser {$slip->adviser_id} -> {$adviserId}");
        }

        $this->info(count($changes).' slip(s) '.($apply ? 'to fix.' : 'would change (dry run — pass --apply).'));

        if ($apply && $changes) {
            $key = 'backups/admission-slip-advisers-'.now()->format('Ymd-His').'.json';
            Storage::disk('s3')->put($key, json_encode(array_map(fn ($c) => [
                'id' => $c['slip']->id, 'adviser_id' => $c['slip']->adviser_id, 'notified_user_ids' => $c['slip']->notified_user_ids,
            ], $changes)));
            $this->info("Backup written to s3://{$key}");

            DB::transaction(function () use ($changes) {
                foreach ($changes as $c) {
                    DB::table('class_admission_slips')->where('id', $c['slip']->id)
                        ->update(['adviser_id' => $c['adviser_id'], 'notified_user_ids' => json_encode($c['notified'])]);
                }
            });
        }

        return self::SUCCESS;
    }
}
