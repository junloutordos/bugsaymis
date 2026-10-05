<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingMinutes;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\SimpleType\Jc;

class MeetingDocxService
{
    public function __construct(private MeetingPdfService $data) {}

    /** @return string path to a temp .docx (caller must delete it) */
    public function render(Meeting $meeting, MeetingMinutes $minutes, bool $withTranscript): string
    {
        $d = $this->data->viewData($meeting, $minutes, $withTranscript);
        Settings::setOutputEscapingEnabled(true); // user text is never treated as markup

        $word = new PhpWord();
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(10.5);

        $section = $word->addSection([
            'marginTop' => Converter::cmToTwip(2), 'marginBottom' => Converter::cmToTwip(2),
            'marginLeft' => Converter::cmToTwip(2), 'marginRight' => Converter::cmToTwip(2),
        ]);
        $section->addHeader()->addImage(public_path('images/report_header.jpeg'), ['width' => 480, 'alignment' => Jc::CENTER]);
        $section->addFooter()->addImage(public_path('images/report_footer.jpeg'), ['width' => 480, 'alignment' => Jc::CENTER]);

        $center = ['alignment' => Jc::CENTER];
        $section->addText('MINUTES OF THE MEETING', ['bold' => true, 'size' => 15, 'color' => '060E50'], $center);
        $section->addText($meeting->title, ['bold' => true, 'size' => 11], $center);
        $section->addText(
            $meeting->started_at?->format('F j, Y').' · '.$meeting->started_at?->format('g:i A').($meeting->venue ? ' · '.$meeting->venue : ''),
            ['size' => 9.5, 'color' => '475569'], $center
        );
        if ($d['draft']) {
            $section->addText('DRAFT — NOT YET APPROVED', ['bold' => true, 'color' => 'B45309', 'size' => 9.5], $center);
        }

        $heading = fn (string $t) => $section->addText(strtoupper($t), ['bold' => true, 'size' => 10, 'color' => '060E50'], ['spaceBefore' => 240, 'spaceAfter' => 60]);

        $heading('Attendees');
        $section->addText(implode('; ', $d['attendees']));

        $c = $d['content'];
        if (! empty($c['summary'])) {
            $heading('Summary');
            $section->addText($c['summary']);
        }
        $paras = fn (?string $t) => array_filter(preg_split('/\R{2,}/', (string) $t), fn ($p) => trim($p) !== '');
        if (! empty($c['opening'])) {
            $heading('Call to Order');
            foreach ($paras($c['opening']) as $p) {
                $section->addText($p);
            }
        }
        if (! empty($c['agenda_items'])) {
            $heading('Agenda and Discussion');
            foreach ($c['agenda_items'] as $i => $a) {
                $section->addText(($i + 1).'. '.$a['title'], ['bold' => true], ['spaceBefore' => 120]);
                foreach ($paras($a['discussion'] ?? '') as $p) {
                    $section->addText($p, null, ['indentation' => ['left' => 360]]);
                }
                foreach ([['Key points', $a['key_points'] ?? []], ['Concerns and clarifications', $a['concerns'] ?? []]] as [$label, $rows]) {
                    if ($rows) {
                        $section->addText($label, ['bold' => true, 'size' => 9, 'color' => '475569'], ['indentation' => ['left' => 360]]);
                        foreach ($rows as $r) {
                            $section->addListItem($r, 1);
                        }
                    }
                }
                if (! empty($a['decision'])) {
                    $run = $section->addTextRun(['indentation' => ['left' => 360]]);
                    $run->addText('Resolution: ', ['bold' => true]);
                    $run->addText($a['decision']);
                }
            }
        }
        if (! empty($c['announcements'])) {
            $heading('Other Matters and Announcements');
            foreach ($c['announcements'] as $x) {
                $section->addListItem($x);
            }
        }
        if (! empty($c['decisions'])) {
            $heading('Decisions');
            foreach ($c['decisions'] as $dec) {
                $section->addListItem($dec['text']);
            }
        }
        if ($d['actions']) {
            $heading('Action Items');
            $table = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 60]);
            $table->addRow();
            foreach ([['#', 500], ['Task', 5200], ['Responsible', 2200], ['Due', 1900]] as [$label, $w]) {
                $table->addCell($w, ['bgColor' => 'EEF2F7'])->addText($label, ['bold' => true, 'size' => 9]);
            }
            foreach ($d['actions'] as $i => $a) {
                $table->addRow();
                $table->addCell(500)->addText((string) ($i + 1), ['size' => 9.5]);
                $table->addCell(5200)->addText($a['task'], ['size' => 9.5]);
                $table->addCell(2200)->addText($a['owner'], ['size' => 9.5]);
                $table->addCell(1900)->addText($a['due'], ['size' => 9.5]);
            }
        }
        if (! empty($c['next_meeting'])) {
            $heading('Next Meeting');
            $section->addText($c['next_meeting']);
        }

        if (! empty($c['adjournment'])) {
            $heading('Adjournment');
            $section->addText($c['adjournment']);
        }

        $section->addTextBreak(2);
        $sig = $section->addTable();
        $sig->addRow();
        $left = $sig->addCell(4700);
        $right = $sig->addCell(4700);
        $left->addText('______________________________', null, $center);
        $left->addText((string) $meeting->organizer?->name, ['bold' => true], $center);
        $left->addText('Prepared by / Recorder', ['size' => 8.5, 'color' => '475569'], $center);
        $right->addText('______________________________', null, $center);
        $right->addText('', ['bold' => true], $center);
        $right->addText('Presiding Officer', ['size' => 8.5, 'color' => '475569'], $center);

        if ($d['transcript']) {
            $section->addPageBreak();
            $heading('Appendix — Transcript');
            foreach ($d['transcript'] as $row) {
                $run = $section->addTextRun(['spaceAfter' => 40]);
                $run->addText($row['time'].'  ', ['size' => 8.5, 'color' => '64748B']);
                $run->addText($row['speaker'].': ', ['bold' => true, 'size' => 9]);
                $run->addText($row['text'], ['size' => 9]);
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mtgdoc');
        IOFactory::createWriter($word, 'Word2007')->save($tmp);

        return $tmp;
    }
}
