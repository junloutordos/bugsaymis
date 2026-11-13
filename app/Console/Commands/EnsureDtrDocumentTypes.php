<?php

namespace App\Console\Commands;

use App\Services\HR\DtrDocumentTypes;
use Illuminate\Console\Command;

class EnsureDtrDocumentTypes extends Command
{
    protected $signature = 'dtr:ensure-document-types';
    protected $description = 'Create the "DTR – Teaching" and "DTR – Non-Teaching" Document Tracking types and their routing steps if missing';

    public function handle(DtrDocumentTypes $types): int
    {
        $types->ensure();
        $this->info('DTR document types are in place.');

        return self::SUCCESS;
    }
}
