<?php

namespace App\Services\Digest;

use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use Carbon\CarbonImmutable;

/** An unsaved edition for previews, tests and "see an example". Nothing is stored or sent. */
class DigestPreview
{
    public function __construct(private PeriodResolver $periods) {}

    /** The period the type would report on next, or the last seven days when that cannot be known. */
    public function edition(DigestType $type): DigestEdition
    {
        $now = CarbonImmutable::now(PeriodResolver::TZ);
        $sendAt = $this->periods->nextSendAt($type->key, $now);
        $period = ($sendAt ? $this->periods->closedPeriod($type->key, $sendAt) : null)
            ?? new DigestPeriod($now->subDays(7)->startOfDay(), $now->subDay()->startOfDay(), $now->subDays(7)->format('j M').' – '.$now->subDay()->format('j M Y'));

        $edition = new DigestEdition([
            'period_start' => $period->start->toDateString(), 'period_end' => $period->end->toDateString(),
            'label' => $period->label,
        ]);
        $edition->setRelation('type', $type);

        return $edition;
    }
}
