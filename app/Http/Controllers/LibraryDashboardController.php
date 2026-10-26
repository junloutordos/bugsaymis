<?php

namespace App\Http\Controllers;

use App\Models\FacultyLoading\SchoolYear;
use App\Services\Library\LibraryDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class LibraryDashboardController extends Controller
{
    public function index(Request $request, LibraryDashboardService $service)
    {
        $today = CarbonImmutable::today('Asia/Manila');
        $range = $request->input('range', '30d');

        [$from, $to] = match ($range) {
            'today' => [$today, $today],
            '7d'    => [$today->subDays(6), $today],
            'month' => [$today->startOfMonth(), $today],
            'sy'    => [$this->schoolYearStart($today), $today],
            default => [$today->subDays(29), $today],
        };
        if (! in_array($range, ['today', '7d', 'month', 'sy', '30d'], true)) {
            $range = '30d';
        }

        // Short cache: the kiosk writes constantly, but a minute-old chart is fine.
        $data = Cache::remember("library.dashboard.{$range}.{$today->toDateString()}", 60, fn () => $service->build($from, $to));

        // library.view can see the totals; named people are for staff who manage the library.
        if (! $request->user()->hasPermission('library.manage')) {
            $data['borrowings']['overdue_list'] = array_map(
                fn ($row) => ['borrower' => null] + $row,
                $data['borrowings']['overdue_list'],
            );
            $data['people']['top_visitors'] = [];
        }

        return Inertia::render('Library/Dashboard', [
            'range' => $range,
            'data'  => $data,
        ]);
    }

    private function schoolYearStart(CarbonImmutable $today): CarbonImmutable
    {
        $sy = SchoolYear::where('is_current', true)->orderByDesc('start_date')->first();
        $start = $sy?->start_date ? CarbonImmutable::parse($sy->start_date) : $today->subDays(29);

        // Cap so a bad school-year record can't make this scan years of rows.
        return $start->gt($today) ? $today->subDays(29) : ($start->lt($today->subYear()) ? $today->subYear() : $start);
    }
}
