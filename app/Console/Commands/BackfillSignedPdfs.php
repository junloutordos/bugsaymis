<?php

namespace App\Console\Commands;

use App\Models\Administration\CoaCertificate;
use App\Models\HR\HrIssuedDocument;
use App\Models\Issuance;
use App\Services\CertificateOfAppearanceService;
use App\Services\Signature\SignedPdfRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Records the PDFs Atlas already stored in S3 before the "Check a PDF file" feature existed, so copies of them show as
 * official. Only the stored file counts: a PDF that was built fresh on each download was never kept, and cannot be
 * recorded afterwards. Dry run unless --apply; safe to repeat; only inserts rows.
 */
class BackfillSignedPdfs extends Command
{
    protected $signature = 'pdf:backfill {--apply : Write the rows (otherwise only report what would be written)}';

    protected $description = 'Record already-stored signed PDFs (issuances, certificates of appearance, HR documents) in the issued-PDF registry';

    public function handle(SignedPdfRegistry $registry): int
    {
        $apply = (bool) $this->option('apply');
        $disk = Storage::disk('s3');
        $totals = [];

        foreach ($this->sources() as $family => $items) {
            $t = ['scanned' => 0, 'recorded' => 0, 'already' => 0, 'unsigned' => 0, 'no_file' => 0, 'not_pdf' => 0];
            foreach ($items as [$path, $type, $id, $needsSignature]) {
                $t['scanned']++;
                if ($needsSignature && ! $registry->hasSignatures($type, $id)) {
                    $t['unsigned']++;

                    continue;
                }
                if (! $path || ! $disk->exists($path)) {
                    $t['no_file']++;

                    continue;
                }
                $bytes = $disk->get($path);
                if (! str_starts_with($bytes, '%PDF')) {
                    $t['not_pdf']++;

                    continue;
                }
                $storedAt = Carbon::createFromTimestamp($disk->lastModified($path), config('app.timezone'));
                if (\App\Models\IssuedPdf::where(['sha256' => hash('sha256', $bytes), 'signable_type' => $type, 'signable_id' => $id])->exists()) {
                    $t['already']++;

                    continue;
                }
                if ($apply) {
                    $registry->register($bytes, $type, $id, null, $storedAt) ? $t['recorded']++ : $t['no_file']++;
                } else {
                    $t['recorded']++;
                }
            }
            $totals[] = array_merge([$family], array_values($t));
        }

        $this->table(['family', 'scanned', $apply ? 'recorded' : 'would record', 'already', 'unsigned', 'no file', 'not a pdf'], $totals);
        $this->info($apply ? 'Applied.' : 'Dry run: nothing was written. Re-run with --apply.');

        return self::SUCCESS;
    }

    /** @return array<string, \Generator> family => yields [s3 path, signable type, signable id, must carry a digital signature] */
    private function sources(): array
    {
        $coa = app(CertificateOfAppearanceService::class);

        return [
            'issuances' => (function () {
                foreach (Issuance::where('status', 'released')->cursor() as $i) {
                    yield ['issuances/'.$i->control_number.'.pdf', Issuance::class, $i->id, true];
                }
            })(),
            'certificates of appearance' => (function () use ($coa) {
                foreach (CoaCertificate::whereNotNull('control_number')->cursor() as $c) {
                    yield [$coa->pdfPath($c), CoaCertificate::class, $c->id, true];
                }
            })(),
            'hr documents' => (function () {
                foreach (HrIssuedDocument::query()->cursor() as $d) {
                    yield [$d->s3_path, HrIssuedDocument::class, $d->id, false];
                }
            })(),
        ];
    }
}
