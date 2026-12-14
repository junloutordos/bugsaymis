<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\PaymentOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Orders of payment and the receipts recorded against them. */
class CollectionsController extends Controller
{
    private const HEADINGS = ['Order number', 'Request number', 'Payer', 'Amount due', 'Amount paid', 'OR number', 'OR date', 'Cashier'];

    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);
        $rows = $this->rows($request, $from, $to);

        return Inertia::render('RequestCenter/Collections', [
            'rows' => $rows, 'total' => $this->total($rows), 'from' => $from, 'to' => $to,
        ]);
    }

    public function export(Request $request)
    {
        [$from, $to] = $this->range($request);
        $rows = $this->rows($request, $from, $to);

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(self::HEADINGS);
        $line = 2;
        foreach ($rows as $r) {
            // Explicit strings, so a name starting with "=" is never run as a formula.
            foreach (array_values($r) as $col => $value) {
                $cell = chr(65 + $col).$line;
                in_array($col, [3, 4], true) ? $sheet->setCellValue($cell, $value) : $sheet->setCellValueExplicit($cell, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $line++;
        }
        $sheet->setCellValue("C{$line}", 'Total')->setCellValue("E{$line}", $this->total($rows));
        foreach (range('A', 'H') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), "collections-{$from}-to-{$to}.xlsx");
    }

    private function range(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $now = now('Asia/Manila');

        return [$data['from'] ?? $now->copy()->startOfMonth()->toDateString(), $data['to'] ?? $now->toDateString()];
    }

    private function rows(Request $request, string $from, string $to): array
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin() || $user->hasPermission('request-center.manage') || $user->hasRole('Cashier') || $user->hasRole('Accountant'), 403);

        // Money counts on the day it was receipted; an order not yet paid is listed by its issue date.
        $window = [Carbon::parse($from, 'Asia/Manila')->startOfDay(), Carbon::parse($to, 'Asia/Manila')->endOfDay()];

        return PaymentOrder::with('request.items.steps')
            ->where(fn ($q) => $q
                ->whereHas('request', fn ($r) => $r->whereNotNull('or_number')->whereDate('or_date', '>=', $from)->whereDate('or_date', '<=', $to))
                ->orWhere(fn ($w) => $w->whereBetween('created_at', $window)->whereHas('request', fn ($r) => $r->whereNull('or_number'))))
            ->orderBy('id')->get()
            ->map(function (PaymentOrder $o) {
                $paid = $o->request->items->flatMap->steps->where('kind', 'payment')->firstWhere('status', 'done');

                return [
                    'number' => $o->number,
                    'request' => $o->request->number,
                    'payer' => $o->request->requester_name,
                    'amount' => (float) $o->amount,
                    'paid' => $o->request->or_number ? (float) $o->request->amount_paid : null,
                    'or_number' => $o->request->or_number,
                    'or_date' => $o->request->or_date ? Carbon::parse($o->request->or_date)->format('Y-m-d') : null,
                    'cashier' => $paid?->completed_by ? \App\Models\User::find($paid->completed_by)?->name : null,
                ];
            })->all();
    }

    /** What has actually been receipted. */
    private function total(array $rows): float
    {
        return round(collect($rows)->sum('paid'), 2);
    }
}
