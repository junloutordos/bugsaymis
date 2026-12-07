<?php

namespace App\Mail;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Notices about approved leave days that have DTR punches: to the employee and their Division Chief when
 * it is found ($kind employee | chief), and to the employee when HR drops the dates ($kind cancelled).
 * The email only links to the leave; nothing changes from the email.
 */
class LeaveAttendanceConflictMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  array<int,string>  $dates  Y-m-d */
    public function __construct(
        public string $kind,
        public LeaveApplication $leave,
        public User $employee,
        public array $dates,
        public string $url,
    ) {}

    public function build()
    {
        $subject = $this->kind === 'cancelled'
            ? "Leave dates cancelled — {$this->leave->control_no}"
            : "DTR punches on a leave date — {$this->leave->control_no}";

        return $this->subject($subject)->view('emails.leave_attendance_conflict');
    }
}
