<?php

namespace App\Services\Delegation;

use App\Models\DelegationRequest;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The printable / archivable record of one delegation: summary, audit trail, and every action taken under it. */
class DelegationReportExporter
{
    public function __construct(private DelegationRequestPresenter $presenter) {}

    /** @return array{request: array<string,mixed>, events: array<int,array<string,mixed>>, ledger: array<int,array<string,mixed>>} */
    private function data(DelegationRequest $r): array
    {
        return ['request' => $this->presenter->request($r), 'events' => $this->presenter->events($r), 'ledger' => $this->presenter->ledger($r, 1000)];
    }

    /** @return array<int,array{0:string,1:string}> */
    private function summary(array $q): array
    {
        $fmt = fn (?string $d) => $d ? date('M j, Y', strtotime($d)) : '—';

        return [
            ['Request no.', $q['request_no']],
            ['Status', $q['status_label']],
            ['Approver (authority delegated)', $q['delegator']['name'] ?? '—'],
            ['Acts in their place', $q['delegate']['name'] ?? '—'],
            ['Period', $fmt($q['starts_on']).' – '.$fmt($q['ends_on'])],
            ['Special Order', trim(($q['so']['number'] ?? '').' · '.($q['so']['source'] === 'issuance' ? 'tagged from Issuances' : 'scan attached'), ' ·')],
            ['Filed by', $q['filed_by'] ?? '—'],
            ['Reason', $q['reason'] ?: '—'],
            ['Approver’s own approvals', $q['pause_delegator'] ? 'Paused during the period' : 'Stay active'],
            ['Decided by', $q['decided_by'] ?: '—'],
        ];
    }

    private function when(?string $iso): string
    {
        return $iso ? \Illuminate\Support\Carbon::parse($iso)->timezone('Asia/Manila')->format('M j, Y g:i A') : '—';
    }

    public function pdf(DelegationRequest $r): string
    {
        $d = $this->data($r);
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $rows = fn (array $items, callable $cells) => implode('', array_map(fn ($i) => '<tr>'.implode('', array_map(fn ($c) => '<td>'.$e($c).'</td>', $cells($i))).'</tr>', $items));

        $html = '<style>
            body{font-family:sans-serif;font-size:10pt;color:#0f172a}
            h1{font-size:15pt;margin:0 0 2pt} h2{font-size:11pt;margin:16pt 0 5pt;color:#0b4aa8;border-bottom:1px solid #cbd5e1;padding-bottom:3pt}
            .sub{color:#64748b;font-size:9pt;margin-bottom:10pt}
            table{width:100%;border-collapse:collapse} td,th{padding:4pt 6pt;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:top;font-size:9pt}
            th{color:#64748b;text-transform:uppercase;font-size:8pt} td.k{width:34%;color:#475569}
        </style>'
        .'<h1>Delegation of Authority</h1><div class="sub">'.$e($d['request']['request_no']).' · generated '.$e(now('Asia/Manila')->format('M j, Y g:i A')).'</div>'
        .'<table>'.$rows($this->summary($d['request']), fn ($r) => [$r[0], $r[1]]).'</table>'
        .'<h2>Audit trail</h2><table><tr><th>When</th><th>Event</th><th>By</th><th>Note</th></tr>'
        .$rows($d['events'], fn ($x) => [$this->when($x['at']), $x['label'], $x['actor'], $x['note'] ?: ''])
        .'</table>'
        .'<h2>Actions taken under this delegation ('.count($d['ledger']).')</h2>'
        .($d['ledger'] ? '<table><tr><th>When</th><th>Action</th><th>Item</th><th>Done by</th></tr>'
            .$rows($d['ledger'], fn ($x) => [$this->when($x['at']), $x['action'], $x['subject'], $x['by']]).'</table>' : '<p class="sub">Nothing has been decided under this delegation.</p>');

        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 16, 'margin_bottom' => 16, 'tempDir' => sys_get_temp_dir()]);
        $mpdf->SetTitle('Delegation of Authority '.$d['request']['request_no']);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    public function xlsx(DelegationRequest $r): string
    {
        $d = $this->data($r);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Delegation');
        $line = 1;
        $sheet->setCellValue('A1', 'Delegation of Authority '.$d['request']['request_no'])->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $line = 3;
        foreach ($this->summary($d['request']) as [$k, $v]) {
            $sheet->setCellValueExplicit("A{$line}", (string) $k, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$line}", (string) $v, DataType::TYPE_STRING);
            $sheet->getStyle("A{$line}")->getFont()->setBold(true);
            $line++;
        }
        $block = function (string $title, array $head, array $rows) use ($sheet, &$line) {
            $line += 1;
            $sheet->setCellValue("A{$line}", $title)->getStyle("A{$line}")->getFont()->setBold(true);
            $line++;
            foreach ($head as $i => $h) {
                $sheet->setCellValue([$i + 1, $line], $h)->getStyle([$i + 1, $line])->getFont()->setBold(true);
            }
            $line++;
            foreach ($rows as $row) {
                foreach ($row as $i => $v) {
                    $sheet->setCellValueExplicit([$i + 1, $line], (string) $v, DataType::TYPE_STRING);
                }
                $line++;
            }
        };
        $block('Audit trail', ['When', 'Event', 'By', 'Note'], array_map(fn ($x) => [$this->when($x['at']), $x['label'], $x['actor'], $x['note'] ?: ''], $d['events']));
        $block('Actions taken under this delegation', ['When', 'Action', 'Item', 'Done by'], array_map(fn ($x) => [$this->when($x['at']), $x['action'], $x['subject'], $x['by']], $d['ledger']));
        foreach (['A' => 34, 'B' => 36, 'C' => 40, 'D' => 40] as $c => $w) {
            $sheet->getColumnDimension($c)->setWidth($w);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'doa');
        (new Xlsx($book))->save($tmp);
        $bytes = file_get_contents($tmp);
        unlink($tmp);

        return $bytes;
    }
}
