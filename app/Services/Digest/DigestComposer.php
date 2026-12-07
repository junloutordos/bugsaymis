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

    /** @return array{subject:string,period_label:string,type_name:string,cadence:string,kpis:array,blocks:array,editors_note:?string}|null */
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

        $kpis = [];
        foreach ($blocks as $block) {
            if (isset(self::KPI_LABELS[$block['key']]) && isset($block['data']['count'])) {
                $kpis[] = ['label' => self::KPI_LABELS[$block['key']], 'value' => number_format((int) $block['data']['count'])];
            }
        }

        $subject = "Your {$type->cadence} digest · {$edition->label}";
        $approvals = collect($blocks)->firstWhere('key', 'approvals');
        if ($approvals && ($approvals['data']['count'] ?? 0) > 0) {
            $subject .= ' · '.number_format((int) $approvals['data']['count']).' waiting for your action';
        }

        return [
            'subject' => $subject,
            'period_label' => $edition->label,
            'type_name' => $type->name,
            'cadence' => $type->cadence,
            'kpis' => array_slice($kpis, 0, 4),
            'blocks' => $blocks,
            'editors_note' => $edition->editors_note,
        ];
    }
}
