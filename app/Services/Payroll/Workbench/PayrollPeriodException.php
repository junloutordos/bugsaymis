<?php

namespace App\Services\Payroll\Workbench;

use RuntimeException;

/** A payroll action the rules do not allow (closed period, missing reason, duplicate month …). */
class PayrollPeriodException extends RuntimeException
{
}
