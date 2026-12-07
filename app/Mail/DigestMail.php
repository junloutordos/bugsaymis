<?php

namespace App\Mail;

use App\Models\Digest\DigestDelivery;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;

/** One person's digest. $content comes from App\Services\Digest\DigestComposer::compose(). */
class DigestMail extends Mailable
{
    public function __construct(
        public User $user,
        public DigestDelivery $delivery,
        public array $content,
        public string $unsubscribeUrl,
        public string $browserUrl,
    ) {}

    public function build(): static
    {
        return $this->subject($this->content['subject'])
            ->view('emails.digest')
            ->text('emails.digest-text')
            ->with([
                'content' => $this->content,
                'firstName' => \Illuminate\Support\Str::before(trim($this->user->nickname ?: $this->user->name), ' '),
                'unsubscribeUrl' => $this->unsubscribeUrl,
                'browserUrl' => $this->browserUrl,
                'preferencesUrl' => route('profile.notifications'),
            ])
            ->withSymfonyMessage(function (Email $message) {
                $headers = $message->getHeaders();
                $headers->addTextHeader('List-Unsubscribe', '<'.$this->unsubscribeUrl.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
