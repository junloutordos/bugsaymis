<?php

namespace App\Mail;

use App\Models\ALP\AlpNotice;
use App\Services\ALP\AlpRichText;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Str;

/** "New ALP notice" for a club member. Carries the headline facts and points to My ALP for the memo itself. */
class AlpNoticeMail extends Mailable
{
    use Queueable;

    private const LABELS = [
        'class_suspension' => 'Class suspension', 'schedule_change' => 'Schedule change', 'memo' => 'Memo',
        'advisory' => 'Advisory', 'announcement' => 'Announcement',
    ];

    /** @param array{title: string, category_label: string, memo_no: ?string, effectivity: ?string, excerpt: string, clubs: string} $summary */
    public function __construct(public readonly string $greetingName, public readonly array $summary) {}

    /** What a notification says about a notice, computed once for the whole club. */
    public static function summaryFor(AlpNotice $notice): array
    {
        $from = $notice->effective_from;
        $to = $notice->effective_to ?? $from;
        $effectivity = null;
        if ($from) {
            $effectivity = $from->isSameDay($to)
                ? $from->format('M j, Y')
                : ($from->year === $to->year ? $from->format('M j').' – '.$to->format('M j, Y') : $from->format('M j, Y').' – '.$to->format('M j, Y'));
        }

        return [
            'title' => $notice->title,
            'category_label' => self::LABELS[$notice->category] ?? 'Notice',
            'memo_no' => $notice->memo_no,
            'effectivity' => $effectivity,
            'excerpt' => Str::limit(AlpRichText::plain($notice->body), 280),
            'clubs' => $notice->cycles->map(fn ($c) => $c->program?->name)->filter()->take(3)->implode(', '),
        ];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->summary['category_label']}: {$this->summary['title']}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.alp_notice');
    }
}
