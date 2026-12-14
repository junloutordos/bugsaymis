<?php

namespace App\Mail;

use App\Models\HR\HazardEmployeeStatement;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class HazardStatementMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public HazardEmployeeStatement $statement,
        public string $recipientName,
    ) {}

    public function build(): static
    {
        $snap   = $this->statement->snapshot;
        $from   = Carbon::parse($snap['period_from']);
        $to     = Carbon::parse($snap['period_to']);
        $month  = $from->isSameMonth($to) && $from->day === 1 ? $from->format('F Y') : $from->format('M j').' – '.$to->format('M j, Y');
        $risk   = $snap['risk_level'] ?? null;
        $days   = (float) (($snap['low_days'] ?? null) ?? ($snap['high_days'] ?? 0));
        $review = $this->statement->review;
        $advance = ($snap['basis'] ?? 'actual') === 'advance';
        if ($advance) {
            $month .= ' (advance computation)';
        }

        return $this->subject("Your Hazard Pay for {$month} is ready for review")
            ->view('emails.hazard_statement')
            ->with([
                'recipientName' => $this->recipientName,
                'month'         => $month,
                'advance'       => $advance,
                'days'          => rtrim(rtrim(number_format($days, 1), '0'), '.'),
                'workingDays'   => (int) ($snap['working_days'] ?? 0),
                'rate'          => (int) round(($snap['rate'] ?? 0) * 100),
                'riskLevel'     => $risk ? ucfirst($risk) : 'Not set',
                'deadline'      => $review?->feedback_deadline ? Carbon::parse($review->feedback_deadline)->format('F j, Y') : null,
                'viewUrl'       => url('/my-hazard/'.$this->statement->id),
            ]);
    }
}
