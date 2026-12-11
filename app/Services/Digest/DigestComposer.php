<?php

namespace App\Services\Digest;

use App\Models\Digest\DigestEdition;
use App\Models\User;
use Carbon\CarbonImmutable;

/** Builds what one person receives for one edition, or null when there is nothing worth sending. */
class DigestComposer
{
    /** Blocks that contribute a number to the KPI strip, with the label shown. */
    private const KPI_LABELS = [
        'approvals' => 'Waiting for you',
        'my_work' => 'Your requests',
        'announcements' => 'Announcements',
        'calendar' => 'Coming up',
    ];

    private const DAILY_KPI_LABELS = [
        'approvals' => 'Waiting for you',
        'calendar' => 'Today',
        'announcements' => 'New',
    ];

    /** Longer summaries read in this order: what is open now, what happened, what is next. */
    private const GROUPS = [
        'approvals' => 0, 'hr_snapshot' => 0,
        'my_work' => 1, 'announcements' => 1, 'whats_new' => 1, 'campus_snapshot' => 1,
        'calendar' => 2,
    ];

    /** @return array{subject:string,period_label:string,type_name:string,cadence:string,lead:string,kpis:array,blocks:array,editors_note:?string}|null */
    public function compose(DigestEdition $edition, User $user): ?array
    {
        $type = $edition->type;
        $period = new DigestPeriod(
            CarbonImmutable::parse($edition->period_start->toDateString(), PeriodResolver::TZ),
            CarbonImmutable::parse($edition->period_end->toDateString(), PeriodResolver::TZ),
            $edition->label,
        );

        $blocks = BlockRegistry::buildFor($type, $user, $period);
        if ($blocks === []) {
            return null;
        }

        $daily = $type->key === 'daily';

        $labels = $daily ? self::DAILY_KPI_LABELS : self::KPI_LABELS;
        $kpis = [];
        foreach ($blocks as $block) {
            $count = $block['data'][$daily && $block['key'] === 'calendar' ? 'today_count' : 'count'] ?? null;
            if (isset($labels[$block['key']]) && $count !== null) {
                $kpis[] = ['label' => $labels[$block['key']], 'value' => number_format((int) $count)];
            }
        }

        $approvals = collect($blocks)->firstWhere('key', 'approvals');
        $waiting = (int) ($approvals['data']['count'] ?? 0);

        if ($daily) {
            $day = $period->arrivalDay();
            $periodLabel = $day->format('l, j F Y');
            $subject = "{$type->name} · {$day->format('D j M')}".($waiting > 0 ? ' · '.number_format($waiting).' waiting for you' : '');
            $lead = 'Here is what needs you today.';
            $names = [
                'approvals' => 'Needs your action',
                'calendar' => 'Your calendar',
                'announcements' => 'New since '.$period->start->format('l'),
            ];
            $blocks = array_map(fn ($b) => ['label' => $names[$b['key']] ?? $b['label']] + $b, $blocks);
        } else {
            $periodLabel = $edition->label;
            $subject = "{$type->name} · {$edition->label}".($waiting > 0 ? ' · '.number_format($waiting).' waiting for your action' : '');
            $lead = 'Here is your '.mb_strtolower($type->name)." for {$edition->label}.";
            $groups = ['Right now', 'Looking back · '.$edition->label, 'Looking ahead'];
            $blocks = collect($blocks)
                ->sortBy(fn ($b) => self::GROUPS[$b['key']] ?? 1)   // stable: the Studio's order holds inside a group
                ->map(fn ($b) => $b + ['group' => $groups[self::GROUPS[$b['key']] ?? 1]])
                ->values()->all();
        }

        return [
            'subject' => $subject,
            'period_label' => $periodLabel,
            'type_name' => $type->name,
            'cadence' => $type->cadence,
            'lead' => $lead,
            'kpis' => array_slice($kpis, 0, 4),
            'blocks' => $blocks,
            'editors_note' => $edition->editors_note,
        ];
    }
}
