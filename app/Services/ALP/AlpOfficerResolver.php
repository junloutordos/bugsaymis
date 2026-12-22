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

    /** Genuine words that are close to a role name but are not a typo of it. */
    private const REAL_WORDS = ['treasury', 'treasure', 'presiding', 'presidency', 'presidential', 'resident'];

    public function officerFor(AlpProgramCycle $cycle, string $slot): ?AlpOfficer
    {
        if (! in_array($slot, self::SLOTS, true)) {
            throw new \InvalidArgumentException("Unknown officer slot: {$slot}");
        }

        $officers = ($cycle->relationLoaded('officers') ? $cycle->officers->loadMissing('membership.student') : $cycle->officers()->with('membership.student')->get())->sortBy('sort_order');
        // An exact role match anywhere wins; a near miss (a typo) is used only when nobody matches exactly.
        $find = fn (string $needle) => $officers->first(fn ($o) => $this->positionSays((string) $o->position, $needle, false))
            ?? $officers->first(fn ($o) => $this->positionSays((string) $o->position, $needle, true));

        $norm = fn ($value) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $value)));
        $headTitle = $norm($cycle->program?->head_officer_title);
        $byHeadTitle = fn () => $headTitle !== '' ? $officers->first(fn ($o) => $norm($o->position) === $headTitle) : null;

        return match ($slot) {
            'president' => $officers->firstWhere('is_president', true) ?? $byHeadTitle() ?? $find('president'),
            'treasurer' => $find('treasurer'),
        };
    }

    /**
     * Whether a free-text position names the role. "Vice ..." never counts. A word counts when it is the role
     * itself or a near miss of it (same first letter, length within one, at most two edits), so a typo such as
     * "Tresurer" or "Presidnet" still resolves (ERR-2026-0228).
     */
    private function positionSays(string $position, string $needle, bool $allowTypos): bool
    {
        $text = strtolower(trim($position));
        if (str_contains($text, 'vice')) {
            return false;
        }
        if (str_contains($text, $needle)) {
            return true;
        }
        if (! $allowTypos) {
            return false;
        }

        foreach (preg_split('/[^a-z]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (in_array($word, self::REAL_WORDS, true)) {
                continue;
            }
            if ($word[0] === $needle[0] && abs(strlen($word) - strlen($needle)) <= 1 && levenshtein($word, $needle) <= 2) {
                return true;
            }
        }

        return false;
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
