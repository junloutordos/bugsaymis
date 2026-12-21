<?php

namespace Tests\Unit;

use App\Services\Atlas\Threats\AccessLogSignals;
use PHPUnit\Framework\TestCase;

class AccessLogSignalsFilterTest extends TestCase
{
    /** A quoted term with spaces (" 403 ") matches nothing in CloudWatch, which left the threats panel blind. */
    public function test_filter_terms_have_no_padding_spaces(): void
    {
        preg_match_all('/"([^"]*)"/', AccessLogSignals::FILTER, $terms);

        $this->assertSame(['403', '404', '429'], $terms[1]);
    }
}
