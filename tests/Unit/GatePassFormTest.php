<?php

namespace Tests\Unit;

use App\Support\GatePassForm;
use PHPUnit\Framework\TestCase;

class GatePassFormTest extends TestCase
{
    private const REV1 = 'PSHS-00-F-HRU-16-Ver02-Rev1-10/18/20';
    private const REV2 = 'PSHS-00-F-HRU-16-Ver02-Rev2-10/25/26';

    public function test_rev2_stamp_uses_the_new_form(): void
    {
        $form = GatePassForm::forRevision('rev2');
        $this->assertSame('rev2', $form['rev']);
        $this->assertSame(self::REV2, $form['footer']);
        $this->assertSame('hr.gatepass_pdf_rev2', $form['view']);
    }

    public function test_rev1_stamp_uses_the_old_form(): void
    {
        $form = GatePassForm::forRevision('rev1');
        $this->assertSame('rev1', $form['rev']);
        $this->assertSame(self::REV1, $form['footer']);
        $this->assertSame('hr.gatepass_pdf_rev1', $form['view']);
    }

    public function test_unstamped_passes_predate_the_new_form(): void
    {
        foreach ([null, '', 'garbage'] as $value) {
            $this->assertSame('rev1', GatePassForm::forRevision($value)['rev']);
        }
    }
}
