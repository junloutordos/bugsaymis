<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;

/**
 * Who the cycle's ALP President / Treasurer is, in one place (the printed forms and the e-signature rules agree).
 * President (the program's head officer) = the officer flagged is_president, else the officer whose position is
 * exactly the program's head-officer title (e.g. the Debate Circle's "Prime Minister" — an exact match, so
 * "Deputy Prime Minister" never counts), else the first officer whose position says "president";
 * Treasurer = the first officer whose position says "treasurer". "Vice ..." never counts.
 */
class AlpOfficerResolver
{
    public const SLOTS = ['president', 'treasurer'];

    public function officerFor(AlpProgramCycle $cycle, string $slot): ?AlpOfficer
    {
        if (! in_array($slot, self::SLOTS, true)) {
            throw new \InvalidArgumentException("Unknown officer slot: {$slot}");
        }

        $officers = ($cycle->relationLoaded('officers') ? $cycle->officers : $cycle->officers()->get())->sortBy('sort_order');
        $find = fn (string $needle) => $officers->first(
            fn ($o) => str_contains(strtolower($o->position), $needle) && ! str_contains(strtolower($o->position), 'vice')
        );

        $norm = fn ($value) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $value)));
        $headTitle = $norm($cycle->program?->head_officer_title);
        $byHeadTitle = fn () => $headTitle !== '' ? $officers->first(fn ($o) => $norm($o->position) === $headTitle) : null;

        return match ($slot) {
            'president' => $officers->firstWhere('is_president', true) ?? $byHeadTitle() ?? $find('president'),
            'treasurer' => $find('treasurer'),
        };
    }

    /** @return string[] the slots this student currently holds in the cycle (membership must be active). */
    public function slotsHeldBy(Student $student, AlpProgramCycle $cycle): array
    {
        $held = [];
        foreach (self::SLOTS as $slot) {
            $membership = $this->officerFor($cycle, $slot)?->membership;
            if ($membership && (int) $membership->student_id === (int) $student->id && $membership->status === 'active') {
                $held[] = $slot;
            }
        }

        return $held;
    }
}
