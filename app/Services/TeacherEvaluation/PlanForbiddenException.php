<?php

namespace App\Services\TeacherEvaluation;

/** A role/ownership failure (HTTP 403), as opposed to a wrong-stage failure (HTTP 422). */
class PlanForbiddenException extends \DomainException
{
}
