<?php

namespace Tests\Unit\Errors;

use App\Services\ErrorReports\ErrorOccurrenceRecorder;
use PHPUnit\Framework\TestCase;

class ErrorOccurrenceRecorderTest extends TestCase
{
    public function test_same_place_gives_same_fingerprint_and_different_place_differs(): void
    {
        $a = ErrorOccurrenceRecorder::fingerprint('RuntimeException', 'app/Foo.php', 10, 'foo.bar');
        $b = ErrorOccurrenceRecorder::fingerprint('RuntimeException', 'app/Foo.php', 10, 'foo.bar');
        $c = ErrorOccurrenceRecorder::fingerprint('RuntimeException', 'app/Foo.php', 11, 'foo.bar');

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertSame(40, strlen($a));
    }
}
