<?php

namespace App\Services\TeacherEvaluation;

class IncompleteFilingException extends \DomainException
{
    public function __construct(public readonly int $incomplete, public readonly int $unreleased)
    {
        parent::__construct("{$incomplete} teacher(s) have no held conference or approved plan, and {$unreleased} result(s) are unreleased.");
    }
}
