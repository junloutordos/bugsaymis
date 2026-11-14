<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes the graduates of one batch as a "pisay-circle.graduates.v1" JSON file.
 * Pisay Circle (the alumni system) imports it. This is the only link between the two systems.
 *
 * Who graduated is decided by batch year, not by students.status: status does not reliably say
 * (batch 2025 is Grade13, batch 2026 is Enrolled). Only students marked Inactive are left out.
 */
class ExportGraduatesForPisayCircle extends Command
{
    protected $signature = 'pisay-circle:export-graduates
        {batch : Batch year, e.g. 2026}
        {--campus-code= : The campus code this file is for, as set up in Pisay Circle (required)}
        {--path= : Where to write the file (default: the system temp folder)}';

    protected $description = 'Export one batch of graduates as a file for Pisay Circle';

    private const NOT_APPLICABLE = ['', '.', '-', 'n/a', 'na', 'n.a', 'n.a.', 'none', 'not applicable'];

    public function handle(): int
    {
        $batch = (int) $this->argument('batch');
        $campus = trim((string) $this->option('campus-code'));

        if ($batch < 2000 || $batch > 2100) {
            $this->error('Give a batch year between 2000 and 2100.');

            return self::FAILURE;
        }
        if ($campus === '') {
            $this->error('--campus-code is required, so the file cannot be loaded into the wrong campus.');

            return self::FAILURE;
        }

        $students = DB::table('students')
            ->where('batch', $batch)
            ->whereRaw("coalesce(status, '') <> 'Inactive'")
            ->orderBy('lastname')->orderBy('firstname')->orderBy('id')
            ->get(['id', 'lastname', 'firstname', 'middlename', 'sex', 'honors', 'birthday', 'lrn']);

        if ($students->isEmpty()) {
            $this->error("No students found for batch {$batch}. No file was written.");

            return self::FAILURE;
        }

        $path = $this->option('path') ?: sys_get_temp_dir()."/graduates-{$batch}.json";

        file_put_contents($path, json_encode([
            'format' => 'pisay-circle.graduates.v1',
            'campus_code' => strtoupper($campus),
            'batch' => $batch,
            'exported_at' => now()->toIso8601String(),
            'graduates' => $students->map(fn ($s) => [
                'ref' => (string) $s->id,
                'last_name' => trim((string) $s->lastname),
                'first_name' => trim((string) $s->firstname),
                'middle_name' => $this->text($s->middlename),
                'sex' => ['male' => 'M', 'female' => 'F'][strtolower(trim((string) $s->sex))] ?? null,
                'honors' => $this->text($s->honors),
                'birth_month' => $this->birthMonth($s->birthday),
                'lrn_last4' => $this->lrnLast4($s->lrn),
            ])->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->info("Wrote {$students->count()} graduates of batch {$batch} to {$path}");

        return self::SUCCESS;
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return in_array(strtolower($value), self::NOT_APPLICABLE, true) ? null : $value;
    }

    /** "2008-03" from a birthday, or null when it is empty, 0000-00-00 or cannot be read. */
    private function birthMonth(?string $birthday): ?string
    {
        $birthday = trim((string) $birthday);

        if ($birthday === '' || str_starts_with($birthday, '0000')) {
            return null;
        }

        try {
            return Carbon::parse($birthday)->format('Y-m');
        } catch (Throwable) {
            return null;
        }
    }

    private function lrnLast4(?string $lrn): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $lrn);

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }
}
