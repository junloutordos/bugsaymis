<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/** One catch-up email listing every error report of a reporter that was resolved before reporter notices existed. */
class ErrorReportResolvedDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param Collection<int,\App\Models\ErrorReport> $reports */
    public function __construct(public User $reporter, public Collection $reports) {}

    public function build(): static
    {
        $n = $this->reports->count();

        return $this
            ->subject($n === 1 ? 'Your error report was resolved' : "{$n} of your error reports were resolved")
            ->view('emails.error_report_resolved_digest');
    }
}
