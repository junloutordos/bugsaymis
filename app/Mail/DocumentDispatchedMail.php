<?php

namespace App\Mail;

use App\Models\Document;
use App\Models\User;
use App\Services\DocumentTracking\DocumentDriveAccess;
use App\Services\DocumentTracking\RoutingSlipService;
use App\Services\GoogleDriveService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent when Records dispatches an external document: to each employee recipient (who opens it in the system)
 * and to each office mailbox (which has no login, so the Routing Packet PDF travels with the email).
 */
class DocumentDispatchedMail extends Mailable
{
    use Queueable, SerializesModels;

    public const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;

    public function __construct(
        public Document $document,
        public string   $recipientName,
        public string   $senderName,
        public ?string  $officeName = null,
        public bool     $attachPacket = false,
        public ?int     $recipientId = null,
    ) {}

    public function build(): static
    {
        $slips = app(RoutingSlipService::class);
        $slip  = $slips->latestSlip($this->document);

        $attached = false;
        if ($this->attachPacket && ! $this->document->is_confidential) {
            $packet = $this->document->attachments()->where('kind', 'packet')->latest('id')->first();
            if ($packet?->gdrive_file_id && (int) $packet->file_size <= self::MAX_ATTACHMENT_BYTES) {
                try {
                    $this->attachData(app(GoogleDriveService::class)->download($packet->gdrive_file_id)['content'], $packet->file_name, ['mime' => 'application/pdf']);
                    $attached = true;
                } catch (\Throwable $e) {
                    logger()->warning('DTS dispatch email: packet could not be attached', ['document' => $this->document->id, 'error' => $e->getMessage()]);
                }
            }
        }

        // Employees also get a direct Drive link; the grant job shares the files with their official email.
        $driveFiles = collect();
        if (! $this->officeName && $this->recipientId && ($user = User::find($this->recipientId)) && ! $this->document->legacy_route_id) {
            $driveFiles = app(DocumentDriveAccess::class)->shareableFor($this->document, $user)->filter(fn($a) => $a->gdrive_link);
        }

        return $this->subject($slips->dispatchSubject($this->document))
            ->view('emails.document_dispatched')
            ->with([
                'document'      => $this->document,
                'recipientName' => $this->recipientName,
                'senderName'    => $this->senderName,
                'officeName'    => $this->officeName,
                'slip'          => $slip,
                'attached'      => $attached,
                'driveFiles'    => $driveFiles,
                'viewUrl'       => $this->officeName ? null : route('document-tracking.show', $this->document->id),
            ]);
    }
}
