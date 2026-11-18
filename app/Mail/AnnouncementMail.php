<?php

namespace App\Mail;

use App\Models\Administration\Announcement;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Announcement $announcement,
        public string $recipientName,
        public bool $isStaff,
        public ?array $poster = null, // ['data' => bytes, 'mime' => string]
    ) {}

    public function build(): static
    {
        return $this->subject("Announcement: {$this->announcement->title}")
            ->view('emails.announcement')
            ->with([
                'announcement'  => $this->announcement,
                'recipientName' => $this->recipientName,
                'viewUrl'       => $this->isStaff ? route('announcements.show', $this->announcement->id) : null,
                'poster'        => $this->poster,
            ]);
    }
}
