<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\IPCRV2\IpcrRaterRule;

/**
 * The approved default chain (docs/superpowers/specs/2026-12-22-ipcr-rating-chain-design.md). Designations are
 * matched by code and categories by name; anything this campus does not have is skipped, and existing rules are
 * left as they are.
 */
class DefaultRatingChain
{
    private const BY_CATEGORY = [
        'ALA Advisory' => ['designation', 'COORD-ALP'],
        'SCALE Advisory' => ['designation', 'COORD-SCALE'],
        'LeAP Advisory' => ['designation', 'COORD-LeAP'],
        'Research Advisory' => ['designation', 'AUH-RES'],
        'Student Conduct Officer' => ['campus_director', null],
        'Special Assignment' => ['campus_director', null],
        'Academic Unit Head' => ['designation', 'ACIDAA', true],
    ];

    private const BY_CODE = [
        'COORD-ALP' => ['designation', 'ACIDSA'],
        'COORD-HRG7&8' => ['designation', 'ACIDSA'],
        'COORD-HRG9&10' => ['designation', 'ACIDSA'],
        'COORD-G11&12' => ['designation', 'ACIDSA'],
        'COORD-SCALE' => ['designation', 'ACIDSA'],
        'COORD-LeAP' => ['designation', 'ACIDSA'],
        'COORD-GPTA' => ['designation', 'ACIDSA'],
        'COORD-ALUMNI' => ['designation', 'ACIDSA'],
        'SG' => ['designation', 'ACIDSA'],
        'COORD-LMS' => ['designation', 'ACIDAA'],
        'COORD-SIPAYP' => ['designation', 'ACIDAA'],
        'COORD-SIPSYP' => ['designation', 'ACIDAA'],
        'COORD-TLO' => ['designation', 'ACIDAA'],
        'COORD-DRRM' => ['campus_director', null],
        'COORD-EXTERNAL' => ['campus_director', null],
        'ACIDAA' => ['role', 'CID Chief', true],
        'ACIDSA' => ['role', 'CID Chief', true],
        'CID-Chief' => ['campus_director', null, true],
        'SSD-Chief' => ['campus_director', null, true],
        'ASSD' => ['designation', 'SSD-Chief'],
        'ASST-FAD' => ['role', 'FAD Chief'],
    ];

    /** Homeroom adviser codes (HRA-G7-A, HAC-G11-B …) by grade. */
    private const HOMEROOM_COORDINATOR = [7 => 'COORD-HRG7&8', 8 => 'COORD-HRG7&8', 9 => 'COORD-HRG9&10', 10 => 'COORD-HRG9&10', 11 => 'COORD-G11&12', 12 => 'COORD-G11&12'];

    private const FIXED = [
        'teaching' => ['academic_unit_head', null],
        'research' => ['designation', 'AUH-RES'],
        'committee_chair' => ['campus_director', null],
        'committee_member' => ['committee_chair', null],
    ];

    /** @return int number of rules created */
    public function apply(): int
    {
        $created = 0;
        $designations = Designation::pluck('id', 'code');

        foreach (self::FIXED as $matchType => $rater) {
            $created += $this->add($matchType, 0, $rater, $designations);
        }

        foreach (DesignationCategory::whereIn('name', array_keys(self::BY_CATEGORY))->pluck('id', 'name') as $name => $id) {
            $created += $this->add('designation_category', $id, self::BY_CATEGORY[$name], $designations);
        }

        foreach ($designations as $code => $id) {
            $rater = self::BY_CODE[$code] ?? null;
            if (! $rater && preg_match('/^(?:HRA|HAC)-G(\d+)-/', $code, $grade) && isset(self::HOMEROOM_COORDINATOR[(int) $grade[1]])) {
                $rater = ['designation', self::HOMEROOM_COORDINATOR[(int) $grade[1]]];
            }
            if ($rater) {
                $created += $this->add('designation', $id, $rater, $designations);
            }
        }

        return $created;
    }

    private function add(string $matchType, int $matchId, array $rater, $designations): int
    {
        [$type, $ref] = $rater;

        if ($type === 'designation') {
            $ref = $designations[$ref] ?? null;
            if (! $ref) {
                return 0;
            }
        }

        return IpcrRaterRule::firstOrCreate(
            ['match_type' => $matchType, 'match_id' => $matchId],
            ['rater_type' => $type, 'rater_ref' => $ref === null ? null : (string) $ref, 'covers_teaching' => $rater[2] ?? false],
        )->wasRecentlyCreated ? 1 : 0;
    }
}
