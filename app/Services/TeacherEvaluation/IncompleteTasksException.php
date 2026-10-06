<?php

namespace App\Services\TeacherEvaluation;

class IncompleteTasksException extends \DomainException
{
    public function __construct(public readonly int $incomplete)
    {
        parent::__construct("{$incomplete} evaluation task(s) are still incomplete.");
    }
}
