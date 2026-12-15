<?php

namespace App\Mail\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use Illuminate\Mail\Mailable;

class StatusMail extends Mailable
{
    private const TITLES = [
        'submitted' => 'We have your request', 'returned' => 'Your request needs something more',
        'ready' => 'Your document is ready for claiming', 'released' => 'Your document was released',
        'disapproved' => 'A document was disapproved', 'survey' => 'How was our service?',
    ];

    public function __construct(
        public RecordRequest $record,
        public string $event,
        public string $link,
        public string $claimLocation = '',
        public ?string $surveyUrl = null,
    ) {}

    public function build(): self
    {
        return $this->subject(self::TITLES[$this->event]." ({$this->record->number})")
            ->view('emails.request-center.status', ['title' => self::TITLES[$this->event]]);
    }
}
