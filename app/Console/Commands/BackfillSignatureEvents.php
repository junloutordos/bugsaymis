<?php

namespace App\Console\Commands;

use App\Models\DigitalSignature;
use App\Services\Signature\SignatureEventRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackfillSignatureEvents extends Command
{
    protected $signature = 'signature:backfill-events {--dry-run : Count what would be copied, writing nothing}';

    protected $description = 'Copy past employee signatures into the signature activity log (safe to run again)';

    public function handle(): int
    {
        $query = DigitalSignature::query()->signedByUsers()
            ->whereNotExists(fn ($q) => $q->from('signature_events')->whereColumn('signature_events.digital_signature_id', 'digital_signatures.id'));

        if ($this->option('dry-run')) {
            $this->info("Would copy {$query->count()} signatures.");

            return self::SUCCESS;
        }

        $copied = 0;
        $query->chunkById(500, function ($rows) use (&$copied) {
            $copied += DB::table('signature_events')->insertOrIgnore($rows->map(fn ($s) => [
                'user_id' => $s->signer_id,
                'digital_signature_id' => $s->id,
                'signable_type' => $s->signable_type,
                'signable_id' => $s->signable_id,
                'document_title' => Str::limit((string) $s->document_title, 250, ''),
                'module' => SignatureEventRecorder::moduleFor($s->signable_type, null),
                'method' => 'not_recorded', // never captured at the time
                'occurred_at' => $s->signed_at,
                'created_at' => now(),
            ])->all());
        });
        $this->info("Copied {$copied} signatures.");

        return self::SUCCESS;
    }
}
