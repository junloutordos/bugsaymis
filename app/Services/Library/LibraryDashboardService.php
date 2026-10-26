<?php

namespace App\Services\Library;

use App\Models\Borrowing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates for the Library Dashboard. Everything reads the scan-time snapshot on
 * library_attendances, so history doesn't shift when a student changes section.
 */
class LibraryDashboardService
{
    public function build(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $today = CarbonImmutable::today('Asia/Manila');

        return [
            'range'       => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'kpis'        => $this->kpis($today, $from, $to),
            'traffic'     => $this->traffic($from, $to),
            'borrowings'  => $this->borrowings($from, $to),
            'collections' => $this->collections(),
            'people'      => $this->people($from, $to),
        ];
    }

    private function scans(CarbonImmutable $from, CarbonImmutable $to)
    {
        return DB::table('library_attendances')
            ->where('scanned_at', '>=', $from->startOfDay()->toDateTimeString())
            ->where('scanned_at', '<=', $to->endOfDay()->toDateTimeString());
    }

    private function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $days[] = $d->toDateString();
        }

        return $days;
    }

    private function kpis(CarbonImmutable $today, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $spark = $today->subDays(13);
        $visits = DB::table('library_attendances')
            ->where('scanned_at', '>=', $spark->startOfDay()->toDateTimeString())
            ->selectRaw('DATE(scanned_at) d, COUNT(*) c')->groupBy('d')->pluck('c', 'd');
        $borrows = DB::table('borrowings')
            ->where('borrow_date', '>=', $spark->toDateString())
            ->selectRaw('borrow_date d, COUNT(*) c')->groupBy('d')->pluck('c', 'd');

        $series = fn ($map) => collect($this->days($spark, $today))->map(fn ($d) => (int) ($map[$d] ?? 0))->all();

        $active = Borrowing::with('collection')->whereNull('return_date')->whereNull('archived_at')->get();
        app(LibraryOverdueService::class)->annotate($active);

        $span = $from->diffInDays($to) + 1;
        $prevTo = $from->subDay();
        $prevFrom = $prevTo->subDays($span - 1);

        $visitsRange = $this->scans($from, $to)->count();
        $visitsPrev = $this->scans($prevFrom, $prevTo)->count();
        $borrowRange = DB::table('borrowings')->whereBetween('borrow_date', [$from->toDateString(), $to->toDateString()])->count();
        $borrowPrev = DB::table('borrowings')->whereBetween('borrow_date', [$prevFrom->toDateString(), $prevTo->toDateString()])->count();

        $todayVisits = $this->scans($today, $today);

        return [
            'visitors_today'  => (clone $todayVisits)->count(),
            'unique_today'    => (clone $todayVisits)->distinct()->count('pisay_systemid'),
            'visits_range'    => $visitsRange,
            'visits_prev'     => $visitsPrev,
            'borrowed_range'  => $borrowRange,
            'borrowed_prev'   => $borrowPrev,
            'borrowed_today'  => DB::table('borrowings')->where('borrow_date', $today->toDateString())->count(),
            'currently_out'   => $active->count(),
            'overdue'         => $active->where('overdue_days', '>', 0)->count(),
            'collection_total' => DB::table('library_collections')->count(),
            'collection_available' => DB::table('library_collections')->where('status', 'Available')->count(),
            'spark_visits'    => $series($visits),
            'spark_borrows'   => $series($borrows),
        ];
    }

    private function traffic(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $this->days($from, $to);

        $rows = $this->scans($from, $to)
            ->selectRaw("DATE(scanned_at) d, COALESCE(sex, 'Unspecified') sex, COUNT(*) c")
            ->groupBy('d', 'sex')->get();

        $daily = [];
        foreach ($days as $d) {
            $daily[$d] = ['date' => $d, 'Male' => 0, 'Female' => 0, 'Unspecified' => 0];
        }
        foreach ($rows as $r) {
            $key = in_array($r->sex, ['Male', 'Female'], true) ? $r->sex : 'Unspecified';
            $daily[$r->d][$key] += (int) $r->c;
        }

        $sections = $this->scans($from, $to)
            ->where('borrower_type', 'student')
            ->selectRaw("COALESCE(NULLIF(section, ''), 'Unassigned') section, MAX(grade_level) grade, "
                ."SUM(sex = 'Male') male, SUM(sex = 'Female') female, COUNT(*) total")
            ->groupBy('section')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => [
                'section' => $r->section, 'grade' => $r->grade ? (int) $r->grade : null,
                'male' => (int) $r->male, 'female' => (int) $r->female, 'total' => (int) $r->total,
            ])->all();

        $grades = $this->scans($from, $to)
            ->where('borrower_type', 'student')->whereNotNull('grade_level')
            ->selectRaw('grade_level g, SUM(sex = \'Male\') male, SUM(sex = \'Female\') female, COUNT(*) total')
            ->groupBy('g')->orderBy('g')->get()
            ->map(fn ($r) => ['grade' => (int) $r->g, 'male' => (int) $r->male, 'female' => (int) $r->female, 'total' => (int) $r->total])->all();

        // weekday (Mon=1..Fri=5 shown; weekend rolls into the grid when it has scans) × hour
        $heat = $this->scans($from, $to)
            ->selectRaw('WEEKDAY(scanned_at) wd, HOUR(scanned_at) hr, COUNT(*) c')
            ->groupBy('wd', 'hr')->get()
            ->map(fn ($r) => ['weekday' => (int) $r->wd, 'hour' => (int) $r->hr, 'count' => (int) $r->c])->all();

        $bySex = $this->scans($from, $to)
            ->selectRaw("COALESCE(sex, 'Unspecified') sex, COUNT(*) c")->groupBy('sex')->pluck('c', 'sex');

        return [
            'daily'    => array_values($daily),
            'sections' => $sections,
            'grades'   => $grades,
            'heatmap'  => $heat,
            'by_sex'   => [
                'Male' => (int) ($bySex['Male'] ?? 0),
                'Female' => (int) ($bySex['Female'] ?? 0),
                'Unspecified' => (int) ($bySex['Unspecified'] ?? 0),
            ],
        ];
    }

    private function borrowings(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $this->days($from, $to);
        $f = $from->toDateString();
        $t = $to->toDateString();

        $out = DB::table('borrowings')->whereBetween('borrow_date', [$f, $t])
            ->selectRaw('borrow_date d, COUNT(*) c')->groupBy('d')->pluck('c', 'd');
        $back = DB::table('borrowings')->whereBetween('return_date', [$f, $t])
            ->selectRaw('return_date d, COUNT(*) c')->groupBy('d')->pluck('c', 'd');

        $trend = collect($days)->map(fn ($d) => [
            'date' => $d, 'borrowed' => (int) ($out[$d] ?? 0), 'returned' => (int) ($back[$d] ?? 0),
        ])->all();

        $byCategory = DB::table('borrowings as b')
            ->join('library_collections as c', 'c.id', '=', 'b.collection_id')
            ->whereBetween('b.borrow_date', [$f, $t])
            ->selectRaw("COALESCE(NULLIF(c.category, ''), 'Uncategorized') name, COUNT(*) c")
            ->groupBy('name')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->c])->all();

        $topTitles = DB::table('borrowings as b')
            ->join('library_collections as c', 'c.id', '=', 'b.collection_id')
            ->whereBetween('b.borrow_date', [$f, $t])
            ->selectRaw('c.title, COUNT(*) c')->groupBy('c.title')->orderByDesc('c')->limit(5)->get()
            ->map(fn ($r) => ['title' => $r->title, 'count' => (int) $r->c])->all();

        $overdue = Borrowing::with('collection')->whereNull('return_date')->whereNull('archived_at')->get();
        app(LibraryOverdueService::class)->annotate($overdue);
        $overdueList = $overdue->where('overdue_days', '>', 0)->sortByDesc('overdue_days')->take(8)->values()
            ->map(fn ($b) => [
                'id' => $b->id,
                'title' => $b->collection->title ?? '—',
                'borrower' => $this->borrowerName($b->borrower_type, $b->borrower_id),
                'due_date' => (string) $b->due_date,
                'days' => $b->overdue_days,
            ])->all();

        return [
            'trend'        => $trend,
            'by_category'  => $byCategory,
            'top_titles'   => $topTitles,
            'overdue_list' => $overdueList,
        ];
    }

    private function collections(): array
    {
        $byStatus = DB::table('library_collections')
            ->selectRaw("COALESCE(NULLIF(status, ''), 'Available') name, COUNT(*) c")->groupBy('name')->orderByDesc('c')->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->c])->all();
        $byType = DB::table('library_collections')
            ->selectRaw("COALESCE(NULLIF(collection_type, ''), 'Other') name, COUNT(*) c")->groupBy('name')->orderByDesc('c')->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->c])->all();
        $byCategory = DB::table('library_collections')
            ->selectRaw("COALESCE(NULLIF(category, ''), 'Uncategorized') name, COUNT(*) c")->groupBy('name')->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->c])->all();

        return ['by_status' => $byStatus, 'by_type' => $byType, 'by_category' => $byCategory];
    }

    private function people(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $mix = $this->scans($from, $to)
            ->selectRaw("CASE WHEN borrower_type = 'employee' THEN COALESCE(employee_group, 'staff') "
                ."WHEN borrower_type = 'student' THEN 'student' ELSE 'unmatched' END grp, COUNT(*) c")
            ->groupBy('grp')->pluck('c', 'grp');

        $residency = $this->scans($from, $to)->where('borrower_type', 'student')
            ->selectRaw("COALESCE(residency, 'Unclassified') name, COUNT(*) c")->groupBy('name')->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->c])->all();

        $top = $this->scans($from, $to)->whereIn('borrower_type', ['student', 'employee'])
            ->selectRaw('student_name name, borrower_type type, MAX(section) section, COUNT(*) c')
            ->groupBy('pisay_systemid', 'student_name', 'borrower_type')
            ->orderByDesc('c')->limit(8)->get()
            ->map(fn ($r) => ['name' => $r->name, 'type' => $r->type, 'section' => $r->section, 'visits' => (int) $r->c])->all();

        return [
            'mix' => [
                'student' => (int) ($mix['student'] ?? 0),
                'faculty' => (int) ($mix['faculty'] ?? 0),
                'staff' => (int) ($mix['staff'] ?? 0),
                'unmatched' => (int) ($mix['unmatched'] ?? 0),
            ],
            'residency' => $residency,
            'top_visitors' => $top,
        ];
    }

    private function borrowerName(?string $type, $id): string
    {
        $type = strtolower((string) $type);
        if ($type === 'student') {
            $s = DB::table('students')->where('id', $id)->first(['lastname', 'firstname']);

            return $s ? strtoupper(trim("{$s->lastname}, {$s->firstname}")) : "Student #{$id}";
        }
        $name = DB::table('users')->where('id', $id)->value('name');

        return $name ? strtoupper($name) : "Employee #{$id}";
    }
}
