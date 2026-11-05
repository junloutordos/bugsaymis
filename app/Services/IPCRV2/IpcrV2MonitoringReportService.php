<?php

namespace App\Services\IPCRV2;

use App\Models\IPCRRatingPeriod;
use App\Models\User;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The printable IPCR V2 Progress Monitoring Report for the viewer's own scope: summary, unit roll-up and the
 * employees who need a supervisor's attention. Built from the same rows as the Progress Monitoring page, so the
 * paper and the screen can never disagree. Document style: navy and hairlines only; red/amber appear solely as status.
 */
class IpcrV2MonitoringReportService
{
    private const NAVY = '#0A2A5E';

    public function __construct(private IpcrV2MonitoringService $monitoring) {}

    public function stream(User $viewer, array $filters): StreamedResponse
    {
        $html = $this->renderHtml($viewer, $filters);

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4',
            'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 16, 'margin_bottom' => 18,
            'tempDir' => sys_get_temp_dir(),
            'default_font' => 'helvetica',
        ]);
        $mpdf->SetTitle('IPCR Progress Monitoring Report');
        $mpdf->SetHTMLFooter('<div style="font-size:7.5pt;color:#667085;border-top:0.4pt solid #D0D5DD;padding-top:4px;">'
            . 'IPCR Progress Monitoring Report &nbsp;·&nbsp; Generated ' . e(now()->format('F j, Y')) . ' &nbsp;·&nbsp; Page {PAGENO} of {nbpg}</div>');
        $mpdf->WriteHTML($html);

        $bytes = $mpdf->Output('', 'S');

        return new StreamedResponse(fn () => print($bytes), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="IPCR_Progress_Monitoring_Report.pdf"',
            'Content-Length'      => strlen($bytes),
        ]);
    }

    public function renderHtml(User $viewer, array $filters): string
    {
        $rows    = $this->monitoring->rows($viewer, $filters);
        $summary = $this->monitoring->summarize($rows);
        $rollup  = $this->monitoring->rollup($rows, $viewer);
        $period  = ($filters['period_id'] ?? null) ? IPCRRatingPeriod::find($filters['period_id'])?->label : null;
        $attention = $rows->whereIn('attention', [IpcrV2MonitoringService::ATTENTION_HIGH, IpcrV2MonitoringService::ATTENTION_WATCH]);
        $navy = self::NAVY;

        $css = <<<CSS
<style>
  body { font-family: helvetica, sans-serif; font-size: 9pt; color: #1D2939; }
  h1 { font-size: 17pt; color: {$navy}; margin: 0 0 2pt 0; font-weight: bold; }
  h2 { font-size: 10.5pt; color: {$navy}; margin: 16pt 0 5pt 0; font-weight: bold; border-bottom: 0.6pt solid {$navy}; padding-bottom: 2pt; }
  .sub { color: #475467; font-size: 9pt; margin-bottom: 10pt; }
  table { border-collapse: collapse; width: 100%; }
  th { text-align: left; font-size: 7.5pt; color: #475467; text-transform: uppercase; border-bottom: 0.6pt solid #98A2B3; padding: 3pt 4pt; }
  td { padding: 4pt 4pt; border-bottom: 0.4pt solid #E4E7EC; vertical-align: top; }
  .num { text-align: right; }
  .muted { color: #667085; }
  .big { font-size: 20pt; font-weight: bold; color: {$navy}; }
  .lab { font-size: 8pt; color: #475467; }
  .high { color: #B42318; font-weight: bold; }
  .watch { color: #B54708; font-weight: bold; }
  .ok { color: #067647; font-weight: bold; }
</style>
CSS;

        $statTable = '<table><tr>'
            . $this->stat('Needs attention', $summary['high'], 'high')
            . $this->stat('Keep an eye on', $summary['watch'], 'watch')
            . $this->stat('On track', $summary['ok'], 'ok')
            . $this->stat('All ratees', $summary['total'], '')
            . '</tr></table>';

        $out = $css
            . '<h1>IPCR Progress Monitoring Report</h1>'
            . '<div class="sub">' . e($this->monitoring->scopeLabel($viewer))
            . ($period ? ' &nbsp;·&nbsp; ' . e($period) : '')
            . ' &nbsp;·&nbsp; as of ' . e(Carbon::today()->format('F j, Y')) . '</div>'
            . $statTable;

        if ($rollup) {
            $out .= '<h2>By ' . ($this->monitoring->isCampusWide($viewer) ? 'division' : 'unit') . '</h2><table><thead><tr>'
                . '<th>' . ($this->monitoring->isCampusWide($viewer) ? 'Division' : 'Unit') . '</th><th class="num">Ratees</th><th class="num">On track</th>'
                . '<th class="num">Keep an eye on</th><th class="num">Needs attention</th><th class="num">Reports overdue</th><th class="num">Milestones overdue</th></tr></thead><tbody>';
            foreach ($rollup as $g) {
                $out .= '<tr><td>' . e($g['label']) . '</td><td class="num">' . $g['total'] . '</td>'
                    . '<td class="num">' . $g['ok'] . ' <span class="muted">(' . $g['pct_ok'] . '%)</span></td>'
                    . '<td class="num">' . $g['watch'] . '</td><td class="num ' . ($g['high'] ? 'high' : '') . '">' . $g['high'] . '</td>'
                    . '<td class="num">' . $g['reports_overdue'] . '</td><td class="num">' . $g['milestones_overdue'] . '</td></tr>';
            }
            $out .= '</tbody></table>';
        }

        $out .= '<h2>Employees who need attention</h2>';
        if ($attention->isEmpty()) {
            $out .= '<p class="muted">No one needs attention in this view.</p>';
        } else {
            $out .= '<table><thead><tr><th>Employee</th><th>Status</th><th class="num">Targets with activity</th><th>Last entry</th><th>Why</th></tr></thead><tbody>';
            foreach ($attention as $r) {
                $reasons = collect($r['reasons'])->map(fn ($x) => '• ' . e($x))->implode('<br>');
                $out .= '<tr><td><b>' . e($r['name']) . '</b><br><span class="muted">' . e((string) $r['position']) . '</span></td>'
                    . '<td>' . e($r['status']) . '<br><span class="' . $r['attention'] . '">' . ($r['attention'] === 'high' ? 'Needs attention' : 'Keep an eye on') . '</span></td>'
                    . '<td class="num">' . $r['items_with_entries'] . ' of ' . $r['items'] . '</td>'
                    . '<td>' . ($r['last_entry'] ? e(Carbon::parse($r['last_entry'])->format('M j, Y')) : '<span class="muted">None</span>') . '</td>'
                    . '<td>' . $reasons . '</td></tr>';
            }
            $out .= '</tbody></table>';
        }

        $out .= '<p class="muted" style="margin-top:14pt;font-size:8pt;">Progress is read from the entries employees log against their IPCR targets, their milestones, their periodic progress reports and the supervisor\'s flags. '
            . 'It supports, and never replaces, the official Q/E/T rating. Untagged diary entries are private and are not included.</p>';

        return $out;
    }

    private function stat(string $label, int $value, string $class): string
    {
        return '<td style="width:25%;border-bottom:none;padding:6pt 4pt 2pt 0;"><div class="big ' . $class . '">' . $value . '</div><div class="lab">' . e($label) . '</div></td>';
    }
}
