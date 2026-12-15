<?php

namespace App\Services\RequestCenter;

use App\Models\CsmResponse;
use App\Models\RequestCenter\Item;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use Carbon\CarbonInterface;

/** The ARTA figures for one month. Null means there is nothing to measure, never zero. */
class ArtaReport
{
    // CSM standard: SQD1 to SQD8 in this order.
    private const DIMENSIONS = ['Responsiveness', 'Reliability', 'Access and facilities', 'Communication', 'Costs', 'Integrity', 'Assurance', 'Outcome'];

    public function __construct(private WorkingDays $days, private RequestPresenter $presenter) {}

    public function month(CarbonInterface $month): array
    {
        $released = $this->released($month);
        $onTime = $released->filter(fn (RecordRequest $r) => $this->presenter->arta($r)['label'] === 'Met')->count();

        $items = $released->flatMap(fn (RecordRequest $r) => $r->items->whereNull('disapproved_at')->map(fn (Item $i) => [
            'name' => $i->name,
            'committed' => $i->processing_days,
            'used' => max(0, $this->days->between($r->received_at, $i->ready_at ?? $r->ready_at) - $i->paused_days),
        ]));

        $answered = fn (string $type) => CsmResponse::where('respondable_type', $type)
            ->whereBetween('created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])->get();
        $answers = $answered(RecordRequest::class);
        $visits = $answered(Ticket::class);
        $score = fn (array $keys, $of = null) => ($values = ($of ?? $answers)->flatMap(fn ($a) => array_map(fn ($k) => $a->{$k}, $keys))->filter(fn ($v) => $v && $v < 6))->isEmpty()
            ? null : round($values->avg(), 1);
        $share = fn (string $key, array $yes, array $of) => ($base = $answers->whereIn($key, $of))->isEmpty()
            ? null : round($base->whereIn($key, $yes)->count() / $base->count() * 100, 1);

        $open = RecordRequest::with('items.steps')->whereIn('status', ['received', 'processing'])->get()
            ->map(fn (RecordRequest $r) => ['r' => $r, 'arta' => $this->presenter->arta($r)]);

        return [
            'released' => $released->count(),
            'on_time' => $onTime,
            'on_time_rate' => $released->isEmpty() ? null : round($onTime / $released->count() * 100, 1),
            'average_days' => $items->isEmpty() ? null : round($items->avg('used'), 1),
            'committed_days' => $items->isEmpty() ? null : round($items->avg('committed'), 1),
            'by_document' => $items->groupBy('name')->map(fn ($g, $name) => [
                'name' => $name, 'used' => round($g->avg('used'), 1), 'committed' => round($g->avg('committed'), 1),
            ])->values()->all(),
            'overdue' => $open->where('arta.tone', 'red')->count(),
            'due_today' => $open->where('arta.label', 'Due today')->count(),
            'attention' => $open->filter(fn ($o) => $o['arta']['tone'] === 'red' || $o['arta']['label'] === 'Due today')
                ->take(20)->map(function ($o) {
                    $step = $o['r']->items->whereNull('disapproved_at')->map(fn (Item $i) => $i->currentStep())->filter()->first();

                    return [
                        'id' => $o['r']->id, 'number' => $o['r']->number,
                        'waiting_at' => $step ? "{$step->name}, {$step->role_name}" : '—', 'arta' => $o['arta'],
                    ];
                })->values()->all(),
            'trend' => collect(range(5, 0))->map(function (int $back) use ($month) {
                $m = $month->copy()->startOfMonth()->subMonthsNoOverflow($back);
                $list = $this->released($m);
                $met = $list->filter(fn (RecordRequest $r) => $this->presenter->arta($r)['label'] === 'Met')->count();

                return ['label' => $m->format('M'), 'on_time' => $met, 'late' => $list->count() - $met];
            })->all(),
            'answered' => $answers->count(),
            'visits' => ['answered' => $visits->count(), 'satisfaction' => $score(array_map(fn ($i) => "sqd{$i}", range(0, 8)), $visits)],
            'satisfaction' => $score(array_map(fn ($i) => "sqd{$i}", range(0, 8))),
            'dimensions' => collect(self::DIMENSIONS)->mapWithKeys(fn ($name, $i) => [$name => $score(['sqd'.($i + 1)])])->all(),
            'charter' => [
                'Know the Charter' => $share('cc1', [1, 2, 3], [1, 2, 3, 4]),
                'Found it easy to see' => $share('cc2', [1, 2], [1, 2, 3, 4]),
                'Said it helped' => $share('cc3', [1, 2], [1, 2, 3]),
            ],
        ];
    }

    public function released(CarbonInterface $month)
    {
        return RecordRequest::with('items.steps')->where('status', 'released')
            ->whereBetween('released_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->orderBy('released_at')->get();
    }
}
