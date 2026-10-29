<?php

namespace App\Jobs;

use App\Models\Document;
use App\Models\User;
use App\Services\DocumentTracking\DocumentDriveAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Gives ONE routed user reader access to a Document Tracking document's Drive files.
 * One job per recipient so a slow or refused grant never blocks the dispatch or the other recipients.
 */
class GrantDocumentDriveAccess implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public function __construct(public int $documentId, public int $userId)
    {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(DocumentDriveAccess $access): void
    {
        $doc  = Document::find($this->documentId);
        $user = User::find($this->userId);

        if (! $doc || ! $user) {
            return;
        }

        $access->grant($doc, $user);
    }

    public function failed(\Throwable $e): void
    {
        logger()->warning('GrantDocumentDriveAccess: gave up', [
            'document_id' => $this->documentId,
            'user_id'     => $this->userId,
            'error'       => $e->getMessage(),
        ]);
    }
}
