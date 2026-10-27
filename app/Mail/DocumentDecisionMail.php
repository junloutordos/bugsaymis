<?php

namespace App\Mail;

use App\Models\Document;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** A decision on an approval step (approved / rejected). Free text only ever goes in $rows, which the view escapes. */
class DocumentDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string,string> $rows */
    public function __construct(
        public Document $document,
        public string $recipientName,
        public string $headline,
        public string $intro,
        public array $rows = [],
        public string $color = '#6366f1',
    ) {}

    public function build(): static
    {
        return $this->subject("[{$this->document->tracking_no}] {$this->headline}")
            ->view('emails.document_status')
            ->with([
                'recipientName' => $this->recipientName,
                'headline'      => $this->headline,
                'intro'         => e($this->intro),
                'document'      => $this->document,
                'extraRows'     => $this->rows,
                'viewUrl'       => route('document-tracking.show', $this->document->id),
                'btnLabel'      => 'Open the document',
                'headerColor'   => $this->color,
            ]);
    }
}
