<?php

namespace App\Mail;

use App\Models\ErrorReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Tells the reporter where their error report stands: received, in progress, resolved or reopened. */
class ErrorReportStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public ErrorReport $report, public string $event) {}

    public function build(): static
    {
        $subject = match ($this->event) {
            'submitted'   => "[{$this->report->report_no}] We received your error report",
            'in_progress' => "[{$this->report->report_no}] Your error report is being worked on",
            'resolved'    => "[{$this->report->report_no}] Your error report was resolved",
            'reopened'    => "[{$this->report->report_no}] Your error report was reopened",
            default       => "[{$this->report->report_no}] Update on your error report",
        };

        return $this->subject($subject)->view('emails.error_report_status');
    }
}
