<?php

namespace Tests\Unit;

use App\Support\NameCase;
use PHPUnit\Framework\TestCase;

class NameCaseTest extends TestCase
{
    public function test_uppercases_including_enye_and_collapses_spaces(): void
    {
        $this->assertSame('VIÑAS', NameCase::upper('Viñas'));
        $this->assertSame('DELA CRUZ JR.', NameCase::upper("  dela   Cruz jr. "));
        $this->assertNull(NameCase::upper(null));
        $this->assertSame('', NameCase::upper(''));
    }

    public function test_upper_fields_only_touches_name_keys(): void
    {
        $out = NameCase::upperFields(['lastname' => 'cruz', 'firstname' => 'ana', 'mother_name' => 'Maria', 'sex' => 'F']);

        $this->assertSame(['lastname' => 'CRUZ', 'firstname' => 'ANA', 'mother_name' => 'Maria', 'sex' => 'F'], $out);
    }
}
