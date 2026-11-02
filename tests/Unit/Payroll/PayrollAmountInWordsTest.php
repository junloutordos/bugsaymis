<?php

namespace Tests\Unit\Payroll;

use App\Services\Payroll\Workbench\PayrollAmountInWords;
use Tests\TestCase;

class PayrollAmountInWordsTest extends TestCase
{
    public function test_the_sheets_own_example(): void
    {
        $this->assertSame(
            'Two Million Three Hundred Sixty Four Thousand and Six Hundred Forty Two Pesos and 34/100 only',
            PayrollAmountInWords::pesos(2364642.34),
        );
    }

    public function test_small_and_round_amounts(): void
    {
        $this->assertSame('One Peso and 00/100 only', PayrollAmountInWords::pesos(1));
        $this->assertSame('One Hundred Pesos and 50/100 only', PayrollAmountInWords::pesos(100.50));
        $this->assertSame('One Hundred One Pesos and 01/100 only', PayrollAmountInWords::pesos(101.01));
        $this->assertSame('Zero Pesos and 00/100 only', PayrollAmountInWords::pesos(0));
        $this->assertSame('Nineteen Pesos and 99/100 only', PayrollAmountInWords::pesos(19.99));
    }

    public function test_group_boundaries(): void
    {
        $this->assertSame('One Million Pesos and 00/100 only', PayrollAmountInWords::pesos(1000000));
        $this->assertSame('Twenty One Thousand Pesos and 05/100 only', PayrollAmountInWords::pesos(21000.05));
        $this->assertSame('One Thousand and One Pesos and 00/100 only', PayrollAmountInWords::pesos(1001));
        $this->assertSame('One Million Two Hundred Thirty Four Thousand and Five Hundred Sixty Seven Pesos and 89/100 only', PayrollAmountInWords::pesos(1234567.89));
    }

    public function test_centavos_do_not_suffer_float_error(): void
    {
        $this->assertSame('Ten Pesos and 29/100 only', PayrollAmountInWords::pesos(10.29));
        $this->assertSame('Two Hundred Twenty Three Thousand and Three Hundred Thirty One Pesos and 17/100 only', PayrollAmountInWords::pesos(223331.17));
    }

    public function test_negative_amounts_are_prefixed(): void
    {
        $this->assertSame('Negative Five Hundred Pesos and 00/100 only', PayrollAmountInWords::pesos(-500));
    }
}
