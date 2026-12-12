<?php

namespace App\Services\Seaap;

use App\Models\ALP\AlpProgramCycle;
use App\Models\Seaap\Period;
use App\Models\Seaap\Task;
use App\Models\User;

/** How far the open adviser evaluation has got: the coordinator's at-a-glance view (dashboard card, sidebar badge). */
class ProgressService
{
    /** Clubs under this response rate are called out. */
    public const LOW_RATE = 50;

    /**
     * @return array<string,mixed>|null null when no evaluation is open
     */
    public function open(): ?array
    {
        $period = Period::where('status', 'open')->latest('id')->first();

        return $period ? $this->forPeriod($period) : null;
    }

    /** @return array<string,mixed> */
    public function forPeriod(Period $period): array
    {
        $rows = Task::where('period_id', $period->id)
            ->selectRaw("alp_program_cycle_id as cycle_id, adviser_id, count(*) as eligible, sum(status = 'submitted') as answered")
            ->groupBy('alp_program_cycle_id', 'adviser_id')->get();

        $clubs = AlpProgramCycle::with('program:id,name')->findMany($rows->pluck('cycle_id'))->keyBy('id');
        $advisers = User::whereIn('id', $rows->pluck('adviser_id'))->pluck('name', 'id');

        $units = $rows->map(function ($r) use ($clubs, $advisers) {
            $eligible = (int) $r->eligible;
            $answered = (int) $r->answered;

            return [
                'cycle_id' => (int) $r->cycle_id,
                'club' => $clubs->get($r->cycle_id)?->program?->name ?? 'Unknown club',
                'adviser' => $advisers->get($r->adviser_id) ?? 'Unknown adviser',
                'eligible' => $eligible,
                'answered' => $answered,
                'rate' => $eligible ? (int) round($answered / $eligible * 100) : 0,
            ];
        })->sortBy([['rate', 'asc'], ['club', 'asc']])->values();

        $eligible = $units->sum('eligible');
        $answered = $units->sum('answered');

        return [
            'id' => $period->id,
            'name' => $period->name,
            'closes_on' => $period->closes_on?->toDateString(),
            'eligible' => $eligible,
            'answered' => $answered,
            'pending' => $eligible - $answered,
            'rate' => $eligible ? (int) round($answered / $eligible * 100) : 0,
            'low_rate' => self::LOW_RATE,
            'clubs' => $units->all(),
        ];
    }

    /** Members who still owe an answer in the open evaluation (sidebar badge). */
    public function pendingCount(): int
    {
        $period = Period::where('status', 'open')->latest('id')->first();

        return $period ? Task::where('period_id', $period->id)->where('status', '!=', 'submitted')->count() : 0;
    }
}
