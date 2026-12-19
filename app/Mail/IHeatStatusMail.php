<?php

namespace App\Mail;

use App\Models\IHeat\Assessment;
use App\Services\IHeat\AssessmentPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** The status email an employee gets as their iHEAT self-assessment moves from submission to the final result. */
class IHeatStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    private const SUBJECTS = [
        'submitted'      => 'We received your iHEAT assessment',
        'edited'         => 'You updated your iHEAT assessment',
        'review_started' => 'The committee is reviewing your iHEAT assessment',
        'adjusted'       => 'The committee adjusted a score in your iHEAT assessment',
        'returned'       => 'Your iHEAT assessment was returned for corrections',
        'declined'       => 'Your iHEAT assessment was declined',
        'approved'       => 'Your iHEAT result is final',
    ];

    /** @param array<string,mixed> $context */
    public function __construct(public Assessment $assessment, public string $stage, public string $headline, public ?string $remarks, public array $context = []) {}

    public function build(): static
    {
        $a = $this->assessment;
        $declared = (float) $a->declared_index;
        $final = $a->final_index !== null ? (float) $a->final_index : $declared;
        $changed = collect(['a', 'b', 'c', 'd', 'e'])->filter(fn ($k) => ($a->final_scores[$k] ?? null) !== ($a->declared_scores[$k] ?? null))->map(fn ($k) => [
            'title' => AssessmentPresenter::COMPONENT_TITLES[$k], 'from' => $a->declared_scores[$k], 'to' => $a->final_scores[$k], 'reason' => ((array) $a->adjustments)[$k]['reason'] ?? null,
        ])->values()->all();

        return $this->subject(self::SUBJECTS[$this->stage] ?? 'Update on your iHEAT assessment')
            ->view('emails.iheat_status')
            ->with([
                'recipientName' => $a->user->name,
                'stage'         => $this->stage,
                'reference'     => $a->reference(),
                'cycle'         => $a->cycle->name,
                'headline'      => $this->headline,
                'remarks'       => $this->remarks,
                'comments'      => collect((array) ($this->context['comments'] ?? []))->filter()->map(fn ($text, $k) => ['title' => AssessmentPresenter::COMPONENT_TITLES[$k] ?? $k, 'text' => $text])->values()->all(),
                'declaredIndex' => number_format($declared, 2),
                'declaredCat'   => $declared > 3 ? 'High Risk' : 'Low Risk',
                'finalIndex'    => number_format($final, 2),
                'finalCat'      => $final > 3 ? 'High Risk' : 'Low Risk',
                'differs'       => number_format($declared, 2) !== number_format($final, 2),
                'changed'       => $changed,
                'viewUrl'       => url('/iheat'),
            ]);
    }
}
