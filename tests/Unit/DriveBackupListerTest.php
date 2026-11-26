<?php

namespace Tests\Unit;

use App\Services\Backup\DriveBackupLister;
use Google\Client as GoogleClient;
use Google\Service\Drive as GoogleDrive;
use Google\Service\Drive\DriveFile;
use Google\Service\Drive\FileList;
use PHPUnit\Framework\TestCase;

class DriveBackupListerTest extends TestCase
{
    private function page(array $names, ?string $token): FileList
    {
        $list = new FileList();
        $list->setFiles(array_map(fn ($n) => new DriveFile(['name' => $n]), $names));
        $list->setNextPageToken($token);

        return $list;
    }

    private function serviceReturning(array $pages, array &$calls): GoogleDrive
    {
        $service = new GoogleDrive(new GoogleClient());
        $service->files = new class($pages, $calls) {
            public function __construct(private array $pages, private array &$calls) {}

            public function listFiles(array $params)
            {
                $this->calls[] = $params;

                return array_shift($this->pages);
            }
        };

        return $service;
    }

    public function test_follows_next_page_token_past_an_empty_first_page(): void
    {
        $calls = [];
        $service = $this->serviceReturning([
            $this->page([], 'tok1'),                  // Drive's empty-page-with-token quirk
            $this->page(['backup_a.sql.gz'], 'tok2'),
            $this->page(['backup_b.sql.gz'], null),
        ], $calls);

        $result = (new DriveBackupLister())->list($service, 'FOLDER');

        $this->assertSame(['backup_a.sql.gz', 'backup_b.sql.gz'], array_map(fn ($f) => $f->getName(), $result['files']));
        $this->assertSame(3, $result['pages']);
        $this->assertArrayNotHasKey('pageToken', $calls[0]);
        $this->assertSame('tok1', $calls[1]['pageToken']);
        $this->assertSame('tok2', $calls[2]['pageToken']);
    }

    public function test_query_excludes_folders_and_trashed(): void
    {
        $calls = [];
        $service = $this->serviceReturning([$this->page([], null)], $calls);

        (new DriveBackupLister())->list($service, 'FOLDER');

        $this->assertStringContainsString("mimeType != 'application/vnd.google-apps.folder'", $calls[0]['q']);
        $this->assertStringContainsString('trashed = false', $calls[0]['q']);
        $this->assertStringContainsString("'FOLDER' in parents", $calls[0]['q']);
    }
}
