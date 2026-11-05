<?php

namespace App\Services\IPCRV2;

use App\Models\Accomplishment;
use App\Models\IPCRV2\IpcrV2Observation;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The per-target "progress trail" a rater sees while rating: milestones, logged entries, the supervisor's latest flag,
 * the notes the viewer is allowed to see, and coaching sessions about that target. Read-only. Callers must already
 * have authorized the viewer for the record.
 */
class IpcrV2TrailService
{
    public function __construct(private IpcrV2ExternalActivityService $external) {}

    /**
     * @return array{items: array<int, array>, general: array{observations: array, coaching: array}}
     */
    public function forRecord(IpcrV2Record $record, User $viewer): array
    {
        $record->loadMissing(['coreItems.milestones', 'supportItems.milestones', 'coachingSessions']);

        $coreIds    = $record->coreItems->pluck('id');
        $supportIds = $record->supportItems->pluck('id');

        $entries = Accomplishment::where('user_id', $record->user_id)
            ->where(fn ($q) => $q->whereIn('ipcr_v2_core_item_id', $coreIds)->orWhereIn('ipcr_v2_support_item_id', $supportIds))
            ->get(['ipcr_v2_core_item_id', 'ipcr_v2_support_item_id', 'accomplishment_date', 'quantity']);

        // Latest supervisor flag per item: later cycles overwrite earlier ones.
        $flags = [];
        DB::table('ipcr_v2_progress_reviews as v')
            ->join('ipcr_v2_progress_reports as p', 'p.id', '=', 'v.progress_report_id')
            ->where('p.ipcr_v2_id', $record->id)
            ->orderBy('p.cycle_end')
            ->get(['v.ipcr_v2_core_item_id as core', 'v.ipcr_v2_support_item_id as support', 'v.flag', 'v.comment', 'p.cycle_key'])
            ->each(function ($row) use (&$flags) {
                $flags[$row->core ? 'core:' . $row->core : 'support:' . $row->support] = ['flag' => $row->flag, 'comment' => $row->comment, 'cycle' => $row->cycle_key];
            });

        $observations = IpcrV2Observation::with('author:id,name')->where('ipcr_v2_id', $record->id)->visibleTo($viewer)
            ->orderByDesc('observed_on')->orderByDesc('id')->get();

        $obs = fn (IpcrV2Observation $o) => [
            'id'         => $o->id,
            'date'       => $o->observed_on->toDateString(),
            'body'       => $o->body,
            'shared'     => $o->shared_with_ratee,
            'mine'       => $o->created_by === $viewer->id,
            'author'     => $o->author?->name,
            'item_key'   => $o->ipcr_v2_core_item_id ? 'core:' . $o->ipcr_v2_core_item_id : ($o->ipcr_v2_support_item_id ? 'support:' . $o->ipcr_v2_support_item_id : null),
        ];
        $session = fn ($c) => [
            'id'            => $c->id,
            'date'          => $c->meeting_date?->toDateString(),
            'activity_type' => $c->activity_type,
            'mechanism'     => $c->mechanism,
            'remarks'       => $c->remarks,
            'conducted_by'  => $c->conducted_by_name,
            'item_key'      => $c->ipcr_v2_core_item_id ? 'core:' . $c->ipcr_v2_core_item_id : ($c->ipcr_v2_support_item_id ? 'support:' . $c->ipcr_v2_support_item_id : null),
        ];

        $detail      = $this->external->detailFor($record);
        $allObs      = $observations->map($obs);
        $allSessions = $record->coachingSessions->map($session);

        $make = function (string $kind, $items) use ($entries, $flags, $allObs, $allSessions, $detail) {
            $col = $kind === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id';
            $today = today();

            return $items->map(function ($i) use ($kind, $col, $entries, $flags, $allObs, $allSessions, $today, $detail) {
                $key  = $kind . ':' . $i->id;
                $mine = $entries->where($col, $i->id);

                return [
                    'key'      => $key,
                    'kind'     => $kind,
                    'id'       => $i->id,
                    'label'    => $i->label,
                    'weight'   => $i->weight_percent,
                    'entries'  => ['count' => $mine->count(), 'quantity' => (float) $mine->sum('quantity'), 'last' => $mine->max(fn ($e) => $e->accomplishment_date->toDateString())],
                    'milestones' => [
                        'total'   => $i->milestones->count(),
                        'done'    => $i->milestones->where('status', 'done')->count(),
                        'overdue' => $i->milestones->filter(fn ($m) => $m->status !== 'done' && $m->due_date && $m->due_date->lt($today))->count(),
                    ],
                    'flag'         => $flags[$key] ?? null,
                    'submissions'  => $detail[$key]['submissions'] ?? null,
                    'committee'    => $detail[$key]['committee'] ?? null,
                    'observations' => $allObs->where('item_key', $key)->values()->all(),
                    'coaching'     => $allSessions->where('item_key', $key)->values()->all(),
                ];
            });
        };

        return [
            'items'   => $make('core', $record->coreItems)->concat($make('support', $record->supportItems))->values()->all(),
            'general' => [
                'observations' => $allObs->whereNull('item_key')->values()->all(),
                'coaching'     => $allSessions->whereNull('item_key')->values()->all(),
            ],
        ];
    }
}
