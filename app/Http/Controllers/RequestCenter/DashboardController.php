<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Services\RequestCenter\ArtaReport;
use App\Services\RequestCenter\RequestPresenter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DashboardController extends Controller
{
    public function __construct(private ArtaReport $report, private RequestPresenter $presenter) {}

    public function index(Request $request)
    {
        $month = $this->month($request);

        return Inertia::render('RequestCenter/Dashboard', [
            'month' => $month->format('Y-m'),
            'report' => $this->report->month($month),
        ]);
    }

    public function export(Request $request)
    {
        $month = $this->month($request);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Request number', 'Documents', 'Received', 'Due', 'Ready', 'Released', 'ARTA result']);

        foreach ($this->report->released($month)->values() as $i => $r) {
            $row = [
                $r->number, $r->items->pluck('name')->join(', '), $r->received_at?->format('Y-m-d'),
                $r->items->whereNull('disapproved_at')->max('due_date')?->format('Y-m-d'),
                $r->ready_at?->format('Y-m-d'), $r->released_at->format('Y-m-d'), $this->presenter->arta($r)['label'],
            ];
            foreach ($row as $col => $value) {
                $sheet->setCellValueExplicit(chr(65 + $col).($i + 2), (string) $value, DataType::TYPE_STRING);
            }
        }
        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), "arta-{$month->format('Y-m')}.xlsx");
    }

    private function month(Request $request): Carbon
    {
        $value = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? now('Asia/Manila')->format('Y-m');

        return Carbon::createFromFormat('Y-m-d', "{$value}-01", config('app.timezone'))->startOfDay();
    }
}
