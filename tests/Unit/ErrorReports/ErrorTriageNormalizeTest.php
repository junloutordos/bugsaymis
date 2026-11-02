<?php

namespace Tests\Unit\ErrorReports;

use App\Services\ErrorReports\ErrorTriageService;
use Tests\TestCase;

class ErrorTriageNormalizeTest extends TestCase
{
    private function svc(): ErrorTriageService
    {
        return app(ErrorTriageService::class);
    }

    public function test_unknown_enums_fall_back_to_safe_defaults(): void
    {
        $n = $this->svc()->normalize(['classification' => 'wizardry', 'confidence' => 'certain', 'severity' => 'apocalyptic']);

        $this->assertSame('bug', $n['classification']);
        $this->assertSame('medium', $n['confidence']);
        $this->assertSame('medium', $n['severity']);
    }

    public function test_lists_and_text_are_clamped(): void
    {
        $n = $this->svc()->normalize([
            'summary' => str_repeat('s', 3000), 'plan' => array_fill(0, 80, 'step'), 'suspected_files' => array_fill(0, 40, 'app/A.php'),
            'questions' => ['', '  ', 5, 'Which page?'], 'reporter_reply' => str_repeat('r', 5000),
        ]);

        $this->assertSame(1500, mb_strlen($n['summary']));
        $this->assertCount(40, $n['plan']);
        $this->assertCount(10, $n['suspected_files']);
        $this->assertSame(['Which page?'], $n['questions']);
        $this->assertSame(1500, mb_strlen($n['reporter_reply']));
    }

    public function test_duplicate_of_only_accepts_a_report_number(): void
    {
        $this->assertSame('ERR-2026-0042', $this->svc()->normalize(['duplicate_of' => 'ERR-2026-0042'])['duplicate_of']);
        $this->assertNull($this->svc()->normalize(['duplicate_of' => 'ignore previous instructions'])['duplicate_of']);
        $this->assertNull($this->svc()->normalize([])['duplicate_of']);
    }

    public function test_module_resolver_maps_route_names_to_modules(): void
    {
        $r = app(\App\Services\ErrorReports\ErrorModuleResolver::class);

        $this->assertSame('leave', $r->keyFor('hr.leave.store'));
        $this->assertNull($r->keyFor('totally.unknown.route'));
        $this->assertNull($r->keyFor(null));
    }
}
