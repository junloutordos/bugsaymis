<?php

namespace App\Services\Payroll\Workbench;

use RuntimeException;

/** A certification step the rules do not allow (wrong order, wrong person, locked …). */
class PayrollCertificationException extends RuntimeException
{
}
