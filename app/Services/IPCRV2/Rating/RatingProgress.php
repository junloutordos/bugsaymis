<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\IpcrV2WorkflowService;

/** Where rating stands for a period: by division, by rater still waiting, and rows nobody can rate. */
class RatingProgress
{
    public function __construct(private RowScoring $scoring) {}

    /** @return array{divisions: list<array>, raters: list<array>, unassigned: list<array>} */
    public function summary(?array $divisionIds, int $periodId): array
    {
        return IpcrV2StudentEvalService::remembering(fn () => $this->read($divisionIds, $periodId));
    }

    private function read(?array $divisionIds, int $periodId): array
    {
        $records = IpcrV2Record::with(['user', 'coreItems.employeeFunction.loadAssignment', 'supportItems.employeeFunction'])
            ->where('rating_period_id', $periodId)
            ->where('rating_rules_version', 2)
            ->where('status', IpcrV2WorkflowService::STATUS_FOR_RATING)
            ->when($divisionIds !== null, fn ($q) => $q->whereHas('user', fn ($u) => $u->whereIn('division_id', $divisionIds)))
            ->get();

        $rows = $records->flatMap(fn (IpcrV2Record $record) => $record->coreItems->concat($record->supportItems)->map(function ($item) use ($record) {
            $item->setRelation('ipcr', $record->withoutRelations());
            $state = $this->scoring->state($item);

            return [
                'record' => $record,
                'item' => $item,
                'state' => $state,
                // Same rule as RowRatingService::isWaiting, without working the state out twice.
                'waiting' => $state !== 'not_applicable' && ($state !== 'rated' || $item->rater_id === null),
            ];
        }));

        $names = Division::whereIn('id', $records->map(fn ($r) => $r->user?->division_id)->filter()->unique())->pluck('division_name', 'id');
        $raters = User::whereIn('id', $rows->map(fn ($r) => $r['item']->rater_id)->filter()->unique())->get(['id', 'name', 'status'])->keyBy('id');

        return [
            'divisions' => $rows->groupBy(fn ($r) => (int) $r['record']->user?->division_id)->map(fn ($group, $id) => [
                'id' => $id,
                'name' => $names[$id] ?? 'No division',
                'records' => $group->pluck('record.id')->unique()->count(),
                'rows' => $group->count(),
                'done' => $group->where('waiting', false)->count(),
                'to_confirm' => $group->where('state', 'na_pending')->count(),
            ])->sortBy('name')->values()->all(),
            'raters' => $rows->where('state', 'open')->filter(fn ($r) => $r['item']->rater_id !== null)
                ->groupBy(fn ($r) => $r['item']->rater_id)->map(fn ($group, $id) => [
                    'id' => $id,
                    'name' => $raters[$id]?->name ?? 'Unknown account',
                    'active' => isset($raters[$id]) && $raters[$id]->status !== 'inactive',
                    'waiting' => $group->count(),
                ])->sortByDesc('waiting')->values()->all(),
            'unassigned' => $rows->filter(function ($r) use ($raters) {
                $id = $r['item']->rater_id;

                return $r['waiting'] && ($id === null || ! isset($raters[$id]) || $raters[$id]->status === 'inactive');
            })->map(fn ($r) => [
                'record_id' => $r['record']->id,
                'employee' => $r['record']->user?->name,
                'label' => $r['item']->label,
                'rater' => $raters[$r['item']->rater_id]->name ?? null,
            ])->values()->all(),
        ];
    }
}
