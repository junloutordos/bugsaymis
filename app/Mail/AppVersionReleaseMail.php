<?php

namespace App\Mail;

use App\Models\AppVersion;
use App\Models\User;
use App\Services\AppVersionHighlights;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AppVersionReleaseMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public AppVersion $version;
    public User $employee;

    public function __construct(AppVersion $version, User $employee)
    {
        $this->version = $version;
        $this->employee = $employee;

        // Reserved for large fan-outs (see docker/supervisord-worker.conf) —
        // never share the default queue with a several-hundred-recipient send.
        $this->onQueue('bulk');
    }

    public function build()
    {
        return $this->subject("What's New in Atlas v{$this->version->version}")
            ->view('emails.app_version_release')
            ->with([
                'version' => $this->version,
                'employee' => $this->employee,
                // Only the slides this recipient may see (same filter as the in-app modal).
                'highlights' => AppVersionHighlights::forUser($this->version->highlights, $this->employee),
            ]);
    }
}
