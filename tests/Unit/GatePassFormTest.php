<?php

namespace Tests\Unit;

use App\Support\GatePassForm;
use PHPUnit\Framework\TestCase;

class GatePassFormTest extends TestCase
{
    private const REV1 = 'PSHS-00-F-HRU-16-Ver02-Rev1-10/18/20';
    private const REV2 = 'PSHS-00-F-HRU-16-Ver02-Rev2-10/25/26';

    public function test_2026_10_25_is_rev1(): void
    {
        $form = GatePassForm::forDate('2026-10-25');
        $this->assertSame('rev1', $form['rev']);
        $this->assertSame(self::REV1, $form['footer']);
        $this->assertSame('hr.gatepass_pdf_rev1', $form['view']);
    }

    public function test_2026_10_26_is_rev2(): void
    {
        $form = GatePassForm::forDate('2026-10-26');
        $this->assertSame('rev2', $form['rev']);
        $this->assertSame(self::REV2, $form['footer']);
        $this->assertSame('hr.gatepass_pdf_rev2', $form['view']);
    }

    public function test_empty_and_garbage_dates_are_rev2(): void
    {
        foreach ([null, '', '   ', 'not-a-date'] as $value) {
            $this->assertSame('rev2', GatePassForm::forDate($value)['rev']);
        }
    }

    public function test_earlier_dates_are_rev1(): void
    {
        $this->assertSame('rev1', GatePassForm::forDate('2026-05-20')['rev']);
    }
}
