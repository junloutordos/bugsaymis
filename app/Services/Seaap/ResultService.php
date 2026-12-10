<?php

namespace App\Services\Seaap;

use App\Models\ALP\AlpProgramCycle;
use App\Models\Seaap\Period;
use App\Models\Seaap\Release;
use App\Models\Seaap\Response;
use App\Models\Seaap\Task;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A "unit" is one club with one adviser: that is what gets scored and released. */
class ResultService
{
    /**
     * Completion and, once the evaluation is closed, the scores of every unit.
     *
     * @return Collection<int, array<string,mixed>>
     */
    public function units(Period $period): Collection
    {
        $tasks = Task::where('period_id', $period->id)->with('student:id,firstname,lastname,middlename')->get()
            ->groupBy(fn (Task $t) => "{$t->alp_program_cycle_id}-{$t->adviser_id}");
        $responses = Response::where('period_id', $period->id)->get()
            ->groupBy(fn (Response $r) => "{$r->alp_program_cycle_id}-{$r->adviser_id}");
        $keys = $tasks->keys()->merge($responses->keys())->unique()->values();
        $ids = $keys->map(fn ($key) => array_map('intval', explode('-', $key)));
        $clubs = AlpProgramCycle::with('program:id,name')->findMany($ids->pluck(0))->keyBy('id');
        $advisers = User::whereIn('id', $ids->pluck(1))->pluck('name', 'id');
        $released = Release::where('period_id', $period->id)->get()->keyBy(fn ($r) => "{$r->alp_program_cycle_id}-{$r->adviser_id}");
        $closed = $period->status === 'closed';

        return $keys->map(function (string $key) use ($tasks, $responses, $clubs, $advisers, $released, $closed) {
            [$cycleId, $adviserId] = array_map('intval', explode('-', $key));
            $own = $tasks->get($key, collect());
            $answers = $responses->get($key, collect());
            $scores = $closed && $answers->isNotEmpty() ? $this->score($answers) : null;
            $eligible = max($own->count(), $answers->count());

            return [
                'cycle_id' => $cycleId,
                'adviser_id' => $adviserId,
                'club' => $clubs->get($cycleId)?->program?->name ?? 'Unknown club',
                'adviser' => $advisers->get($adviserId) ?? 'Unknown adviser',
                'eligible' => $eligible,
                'respondents' => $answers->count(),
                'rate' => $eligible ? (int) round($answers->count() / $eligible * 100) : 0,
                'pending_students' => $own->where('status', '!=', 'submitted')
                    ->map(fn (Task $t) => $t->student ? trim("{$t->student->lastname}, {$t->student->firstname}") : 'Unknown student')
                    ->sort()->values()->all(),
                'overall' => $scores['overall'] ?? null,
                'dimension_means' => $scores ? array_column($scores['dimensions'], 'mean', 'key') : [],
                'released_at' => $released->get($key)?->released_at?->toIso8601String(),
            ];
        })->sortBy('club', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * The full result of one unit. $forAdviser applies the comment threshold and moderation.
     *
     * @return array<string,mixed>
     */
    public function forUnit(Period $period, int $cycleId, int $adviserId, bool $forAdviser): array
    {
        $responses = $this->unitQuery(Response::class, $period, $cycleId, $adviserId)->orderBy('id')->get();
        $eligible = max($this->unitQuery(Task::class, $period, $cycleId, $adviserId)->count(), $responses->count());
        $minimum = (int) config('seaap.min_respondents_for_comments');
        $withheld = $forAdviser && $responses->count() < $minimum;
        $release = $this->unitQuery(Release::class, $period, $cycleId, $adviserId)->first();

        $comments = fn (string $field) => $withheld ? [] : $responses
            ->reject(fn (Response $r) => $forAdviser && $r->{"{$field}_hidden"})
            ->map(fn (Response $r) => $forAdviser
                ? ['text' => $r->{$field}]
                : ['id' => $r->id, 'text' => $r->{$field}, 'hidden' => $r->{"{$field}_hidden"}])
            ->values()->all();

        return [
            'cycle_id' => $cycleId,
            'adviser_id' => $adviserId,
            'club' => AlpProgramCycle::with('program:id,name')->find($cycleId)?->program?->name ?? 'Unknown club',
            'adviser' => User::whereKey($adviserId)->value('name') ?? 'Unknown adviser',
            'eligible' => $eligible,
            'respondents' => $responses->count(),
            'released_at' => $release?->released_at?->toIso8601String(),
            'minimum_for_comments' => $minimum,
            'comments_withheld' => $withheld,
            'comments' => ['strengths' => $comments('strengths'), 'suggestions' => $comments('suggestions')],
        ] + $this->score($responses);
    }

    /** Club-by-club table for the BOT 163 report, shaped for AlpConsolidatedReportExport. */
    public function summary(Period $period): array
    {
        $units = $this->units($period);
        $columns = [
            ['key' => 'club', 'label' => 'Club', 'numeric' => false],
            ['key' => 'adviser', 'label' => 'Adviser', 'numeric' => false],
            ['key' => 'eligible', 'label' => 'Members', 'numeric' => true],
            ['key' => 'respondents', 'label' => 'Responded', 'numeric' => true],
            ['key' => 'rate', 'label' => 'Response rate (%)', 'numeric' => true],
        ];
        foreach (config('seaap.dimensions') as $key => $dimension) {
            $columns[] = ['key' => $key, 'label' => $dimension['title'], 'numeric' => true];
        }
        $columns[] = ['key' => 'overall', 'label' => 'Overall rating', 'numeric' => true];
        $eligible = $units->sum('eligible');

        return [
            'title' => 'Student Evaluation of ALP Adviser Performance',
            'columns' => $columns,
            'rows' => $units->map(fn (array $u) => [
                'club' => $u['club'], 'adviser' => $u['adviser'], 'eligible' => $u['eligible'], 'respondents' => $u['respondents'],
                'rate' => $u['rate'], 'overall' => $u['overall'] ?? '',
            ] + $u['dimension_means'] + array_fill_keys(array_keys(config('seaap.dimensions')), ''))->all(),
            'totals' => [
                'club' => 'All clubs', 'eligible' => $eligible, 'respondents' => $units->sum('respondents'),
                'rate' => $eligible ? (int) round($units->sum('respondents') / $eligible * 100) : 0,
            ],
        ];
    }

    public function release(Period $period, int $cycleId, int $adviserId, User $by): void
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Close the evaluation before releasing results.');
        }
        if (! $this->unitQuery(Response::class, $period, $cycleId, $adviserId)->exists()) {
            throw new \DomainException('No student has answered for this club, so there is no result to release.');
        }

        $release = DB::transaction(function () use ($period, $cycleId, $adviserId, $by) {
            // Unsent drafts are opinions with a name on them: they go as soon as results leave the coordinator.
            Task::where('period_id', $period->id)->where('status', '!=', 'submitted')->update(['draft' => null, 'status' => 'pending']);

            return Release::firstOrCreate(
                ['period_id' => $period->id, 'alp_program_cycle_id' => $cycleId, 'adviser_id' => $adviserId],
                ['released_by' => $by->id, 'released_at' => now()],
            );
        });

        if ($release->wasRecentlyCreated && ($adviser = User::find($adviserId))) {
            NotificationService::notifyUser($adviser, 'ALP Adviser Evaluation', $period->name, 'Your result is ready',
                route('alp.seaap.result', [$period->id, $cycleId, $adviserId]));
        }
    }

    /** @return int how many were newly released */
    public function releaseAll(Period $period, User $by): int
    {
        $pending = $this->units($period)->filter(fn (array $u) => $u['respondents'] > 0 && ! $u['released_at']);
        if ($period->status !== 'closed') {
            throw new \DomainException('Close the evaluation before releasing results.');
        }
        $pending->each(fn (array $u) => $this->release($period, $u['cycle_id'], $u['adviser_id'], $by));

        return $pending->count();
    }

    public function unrelease(Period $period, int $cycleId, int $adviserId): void
    {
        $this->unitQuery(Release::class, $period, $cycleId, $adviserId)->delete();
    }

    public function moderate(Period $period, Response $response, string $field, bool $hidden): void
    {
        if ($this->unitQuery(Release::class, $period, $response->alp_program_cycle_id, $response->adviser_id)->exists()) {
            throw new \DomainException('This result is already released. Withdraw it before changing which comments show.');
        }
        $response->update(["{$field}_hidden" => $hidden]);
    }

    public function isReleased(Period $period, int $cycleId, int $adviserId): bool
    {
        return $this->unitQuery(Release::class, $period, $cycleId, $adviserId)->exists();
    }

    /** @param class-string<\Illuminate\Database\Eloquent\Model> $model */
    private function unitQuery(string $model, Period $period, int $cycleId, int $adviserId)
    {
        return $model::query()->where('period_id', $period->id)->where('alp_program_cycle_id', $cycleId)->where('adviser_id', $adviserId);
    }

    /** Item mean; dimension mean = mean of its item means; overall = mean of all item means. */
    private function score(Collection $responses): array
    {
        $means = [];
        foreach (array_keys(config('seaap.items')) as $item) {
            $means[$item] = $responses->isEmpty() ? null : $responses->avg(fn (Response $r) => (int) $r->answers[$item]);
        }
        $average = fn (array $values) => $responses->isEmpty() ? null : round(array_sum($values) / count($values), 2);

        $dimensions = [];
        foreach (config('seaap.dimensions') as $key => $dimension) {
            $dimensions[] = [
                'key' => $key,
                'title' => $dimension['title'],
                'mean' => $average(array_map(fn ($i) => $means[$i], $dimension['items'])),
                'items' => array_map(fn ($i) => [
                    'number' => $i,
                    'text' => config("seaap.items.{$i}"),
                    'mean' => $means[$i] === null ? null : round($means[$i], 2),
                    'distribution' => collect([5, 4, 3, 2, 1])->map(fn ($score) => [
                        'score' => $score,
                        'count' => $responses->filter(fn (Response $r) => (int) $r->answers[$i] === $score)->count(),
                    ])->all(),
                ], $dimension['items']),
            ];
        }

        return ['overall' => $average(array_values($means)), 'dimensions' => $dimensions];
    }
}
