<?php

namespace App\Http\Controllers;

use App\Exports\Library\LibraryReportExport;
use App\Services\Library\LibraryReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class LibraryReportsController extends Controller
{
    public function index(Request $request, LibraryReportService $reports)
    {
        [$from, $to, $category] = $this->params($request);

        return Inertia::render('Library/Reports', [
            'filters'      => ['from' => $from, 'to' => $to, 'category' => $category],
            'categories'   => LibraryReportService::CATEGORIES,
            'mostBorrowed' => $reports->mostBorrowed($from, $to, $category),
            'frequent'     => $reports->frequentUsers($from, $to, $category),
        ]);
    }

    public function export(Request $request, LibraryReportService $reports)
    {
        $type = $request->validate(['type' => 'required|in:most-borrowed,frequent-users'])['type'];
        [$from, $to, $category] = $this->params($request);
        $label = $category ? LibraryReportService::CATEGORIES[$category] : 'All borrowers';

        if ($type === 'most-borrowed') {
            $rows = collect($reports->mostBorrowed($from, $to, $category, 500))
                ->map(fn ($r) => [$r['rank'], $r['accession'], $r['call_no'], $r['title'], $r['author'], $r['category'], $r['borrowings']])->all();
            $export = new LibraryReportExport(['Rank', 'Accession No.', 'Call No.', 'Title', 'Author', 'Category', 'Times Borrowed'], $rows);
        } else {
            $rows = collect($reports->frequentUsers($from, $to, $category, 500))
                ->map(fn ($r) => [$r['rank'], $r['name'], $r['group_label'], $r['section'], $r['visits'], $r['borrowings'], $r['total']])->all();
            $export = new LibraryReportExport(['Rank', 'Name', 'Category', 'Section', 'Library Visits', 'Borrowings', 'Total'], $rows);
        }

        $file = sprintf('library-%s-%s_%s-%s.xlsx', $type, $from, $to, str($label)->slug());

        return Excel::download($export, $file);
    }

    private function params(Request $request): array
    {
        $today = CarbonImmutable::today('Asia/Manila');
        $from = $request->date('from')?->toDateString() ?? $today->subDays(89)->toDateString();
        $to = $request->date('to')?->toDateString() ?? $today->toDateString();
        $category = $request->input('category');
        $category = isset(LibraryReportService::CATEGORIES[$category]) ? $category : null;

        return [$from, $to, $category];
    }
}
