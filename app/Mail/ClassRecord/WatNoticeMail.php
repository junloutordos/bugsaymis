<?php

namespace App\Mail\ClassRecord;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Generic Weekly Assessment Tracker notice (revision requested, returned, reminder digest). Same
 * layout as the class-record decision mails. $intro is rendered unescaped by the view, so callers
 * must e() any user-supplied text they interpolate into it.
 */
class WatNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  array<string, string>  $rows */
    public function __construct(
        public User $recipient,
        public string $mailSubject,
        public string $headline,
        public string $intro,
        public array $rows,
        public string $url,
        public string $btnLabel = 'Open Weekly Assessment Tracker',
        public string $color = '#6366f1',
    ) {}

    public function build(): static
    {
        return $this->subject($this->mailSubject)->view('emails.class-record-quarter-decision')->with([
            'recipientName' => $this->recipient->name,
            'headline' => $this->headline,
            'intro' => $this->intro,
            'extraRows' => $this->rows,
            'viewUrl' => $this->url,
            'btnLabel' => $this->btnLabel,
            'headerColor' => $this->color,
        ]);
    }
}
