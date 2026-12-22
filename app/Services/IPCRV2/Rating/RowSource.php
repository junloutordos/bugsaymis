<?php

namespace App\Services\IPCRV2\Rating;

/** One thing a person is rated on: enough to decide who rates it. */
final readonly class RowSource
{
    public const TEACHING = 'teaching';
    public const RESEARCH = 'research';
    public const DESIGNATION = 'designation';
    public const COMMITTEE_CHAIR = 'committee_chair';
    public const COMMITTEE_MEMBER = 'committee_member';
    public const PERSONNEL_PLAN = 'personnel_plan';
    public const OTHER = 'other';

    public function __construct(
        public string $kind,
        public string $label,
        public ?int $designationId = null,
        public ?int $committeeId = null,
        public ?int $planId = null,
    ) {
    }
}
