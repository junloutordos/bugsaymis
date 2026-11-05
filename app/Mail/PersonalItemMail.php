<?php

namespace App\Mail;

use App\Models\Document;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class PersonalItemMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Document $document,
        public string   $recipientName,
        public string   $loggedBy,
    ) {}

    public function build(): static
    {
        return $this->subject('A personal item is waiting for you at Records')
                    ->view('emails.personal_item')
                    ->with([
                        'recipientName' => $this->recipientName,
                        'description'   => $this->document->subject,
                        'receivedOn'    => $this->document->date_received?->format('F j, Y') ?? now()->format('F j, Y'),
                        'loggedBy'      => $this->loggedBy,
                        'viewUrl'       => route('document-tracking.show', $this->document->id),
                    ]);
    }
}
