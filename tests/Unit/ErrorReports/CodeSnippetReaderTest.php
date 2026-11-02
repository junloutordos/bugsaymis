<?php

namespace Tests\Unit\ErrorReports;

use App\Services\ErrorReports\CodeSnippetReader;
use Tests\TestCase;

class CodeSnippetReaderTest extends TestCase
{
    private function frame(string $file, int $line = 20): array
    {
        return ['file' => $file, 'line' => $line, 'function' => 'x'];
    }

    public function test_returns_15_lines_of_context_around_an_app_frame(): void
    {
        $out = (new CodeSnippetReader)->forFrames([$this->frame('app/Models/ErrorReport.php', 20)]);

        $this->assertCount(1, $out);
        $this->assertSame('app/Models/ErrorReport.php', $out[0]['file']);
        $this->assertSame(5, $out[0]['start']);
        $this->assertStringContainsString('class ErrorReport', $out[0]['lines']);
        $this->assertLessThanOrEqual(31, count(explode("\n", rtrim($out[0]['lines']))));
    }

    public function test_frontend_source_is_allowed(): void
    {
        $this->assertCount(1, (new CodeSnippetReader)->forFrames([$this->frame('resources/js/app.js', 10)]));
    }

    public function test_secrets_config_vendor_storage_database_and_traversal_are_never_read(): void
    {
        $denied = ['.env', 'config/app.php', 'vendor/autoload.php', '../.env', 'app/../.env', 'app/../config/app.php',
            'database/migrations/2026_11_02_100000_add_guided_reporting_to_error_reports.php', 'storage/logs/laravel.log', 'app/.env', '/etc/passwd'];

        foreach ($denied as $file) {
            $this->assertSame([], (new CodeSnippetReader)->forFrames([$this->frame($file, 1)]), "should not read {$file}");
        }
    }

    public function test_missing_files_and_at_most_three_frames(): void
    {
        $frames = [
            $this->frame('app/Models/DoesNotExist.php'), $this->frame('app/Models/ErrorReport.php'), $this->frame('app/Models/ErrorOccurrence.php'),
            $this->frame('app/Models/ErrorReportEvent.php'), $this->frame('app/Models/User.php'),
        ];

        $out = (new CodeSnippetReader)->forFrames($frames, 3);

        $this->assertCount(3, $out);
        $this->assertSame('app/Models/ErrorReport.php', $out[0]['file']);
    }
}
