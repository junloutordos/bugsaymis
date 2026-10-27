<?php

namespace App\Http\Controllers\Planning;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Office;
use App\Models\Planning\CalendarActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Budget Officer / Planning Officer view: programmed vs pending vs released budget per calendar entry. */
class CalendarBudgetReportController extends Controller
{
    public function index(Request $request)
    {
        [$rows, $summary] = $this->build($request);

        return Inertia::render('Planning/Calendar/BudgetReport', [
            'rows'         => $rows,
            'summary'      => $summary,
            'filters'      => $request->only(['school_year_id', 'office_id', 'kind', 'status']) + ['school_year_id' => $this->schoolYearId($request)],
            'schoolYears'  => SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']),
            'offices'      => Office::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$rows] = $this->build($request);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8 (₱, ñ)
            fputcsv($out, ['Title', 'Kind', 'Status', 'Date/s', 'Office', 'Proponent', 'Budget', 'Available', 'Linked competitions', 'Awards']);
            // A cell starting with = + - @ is run as a formula by Excel; a leading apostrophe makes it plain text.
            $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
            foreach ($rows as $r) {
                fputcsv($out, [$safe($r['title']), $r['kind'], $r['status'], implode('; ', $r['dates']), $safe($r['office_name']), $safe($r['proponent_name']),
                    number_format($r['budget'], 2, '.', ''), number_format($r['budget_remaining'], 2, '.', ''), $r['competitions'], $r['awards']]);
            }
            fclose($out);
        }, 'calendar-of-activities-budget.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function schoolYearId(Request $request): ?int
    {
        return $request->integer('school_year_id') ?: SchoolYear::where('is_current', true)->value('id');
    }

    /** @return array{0: list<array>, 1: array<string,float|int>} */
    private function build(Request $request): array
    {
        $entries = CalendarActivity::with(['dates', 'proponent:id,name', 'office:id,name'])
            ->when($this->schoolYearId($request), fn ($q, $id) => $q->where(fn ($w) => $w->where('school_year_id', $id)->orWhereNull('school_year_id')))
            ->when($request->filled('office_id'), fn ($q) => $q->where('office_id', $request->integer('office_id')))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->get()
            ->sortBy(fn ($a) => $a->dates->first()?->date?->format('Y-m-d') ?? '9999')
            ->values();

        $ids = $entries->where('kind', 'competition')->pluck('id'); // only competition entries carry linked records
        $competitions = DB::table('competitions')->whereIn('calendar_activity_id', $ids)->select('calendar_activity_id', DB::raw('COUNT(*) as n'))->groupBy('calendar_activity_id')->pluck('n', 'calendar_activity_id');
        $awards = DB::table('competition_participants as p')->join('competitions as c', 'c.id', '=', 'p.competition_id')
            ->whereIn('c.calendar_activity_id', $ids)->whereNotNull('p.award')->where('p.award', '<>', '')->where('p.role', 'participant')
            ->select('c.calendar_activity_id', DB::raw('COUNT(*) as n'))->groupBy('c.calendar_activity_id')->pluck('n', 'calendar_activity_id');

        $rows = $entries->map(fn (CalendarActivity $a) => [
            'id'               => $a->id,
            'title'            => $a->title,
            'kind'             => $a->kind,
            'status'           => $a->status,
            'dates'            => $a->dates->pluck('date')->map->format('Y-m-d')->all(),
            'office_name'      => $a->office?->name,
            'proponent_name'   => $a->proponent?->name,
            'budget'           => (float) $a->budget,
            'budget_remaining' => (float) $a->budget_remaining,
            'competitions'     => (int) ($competitions[$a->id] ?? 0),
            'awards'           => (int) ($awards[$a->id] ?? 0),
        ])->all();

        $sum = fn (array $statuses) => (float) $entries->whereIn('status', $statuses)->sum('budget');
        $cancelledIds = $entries->where('status', 'cancelled')->pluck('id');
        $onCalendar = $sum(['programmed', 'rescheduled', 'completed']);
        $pending = $sum(['proposed']);

        return [$rows, [
            'on_calendar' => $onCalendar,
            'pending'     => $pending,
            'net'         => $onCalendar + $pending,
            'cancelled'   => $sum(['cancelled']),
            'reallocated' => (float) DB::table('calendar_proposal_cancellations as c')->join('calendar_proposals as p', 'p.id', '=', 'c.proposal_id')
                ->whereIn('c.cancelled_activity_id', $cancelledIds)->where('p.status', 'logged')->sum('c.budget_released'),
            'entries'     => $entries->where('status', '<>', 'cancelled')->count(),
        ]];
    }
}
