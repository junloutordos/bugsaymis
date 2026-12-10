<?php

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupRetention;
use App\Services\Backup\DriveBackupLister;
use App\Services\Backup\DriveBackupPruner;
use App\Services\Backup\DriveBackupUploader;
use Carbon\CarbonImmutable;
use Google\Service\Drive as GoogleDrive;
use Google\Service\Drive\DriveFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Keep everything for 7 days, one a day for 30 days, one a month for 12 months; trash the rest. */
class BackupRetentionTest extends TestCase
{
    private \ArrayObject $trashed;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.timezone' => 'Asia/Manila', 'backup.alert_emails' => ['ops@example.test']]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 18:00:00', 'Asia/Manila'));
        $this->trashed = new \ArrayObject();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function file(string $manila): DriveFile
    {
        $at = CarbonImmutable::parse($manila, 'Asia/Manila');

        return new DriveFile(['id' => $manila, 'name' => 'backup_'.$at->format('Y-m-d_H-i-s').'.sql.gz', 'createdTime' => $at->utc()->format('Y-m-d\TH:i:s.v\Z')]);
    }

    /** @param list<string> $times */
    private function expired(array $times): array
    {
        return array_map(fn (DriveFile $f) => $f->getId(), app(BackupRetention::class)->expired(array_map($this->file(...), $times), CarbonImmutable::now()));
    }

    public function test_everything_from_the_last_seven_days_is_kept(): void
    {
        $this->assertSame([], $this->expired(['2026-12-05 00:00:00', '2026-12-05 06:00:00', '2026-12-10 12:00:00']));
    }

    public function test_up_to_thirty_days_only_the_last_of_each_day_is_kept(): void
    {
        $this->assertSame(['2026-11-20 06:00:00'], $this->expired(['2026-11-20 06:00:00', '2026-11-20 17:00:00', '2026-12-10 12:00:00']));
    }

    public function test_up_to_twelve_months_only_the_last_of_each_month_is_kept(): void
    {
        $this->assertSame(
            ['2026-06-01 08:00:00', '2026-06-29 08:00:00'],
            $this->expired(['2026-06-01 08:00:00', '2026-06-29 08:00:00', '2026-06-30 08:00:00', '2026-01-31 08:00:00', '2026-12-10 12:00:00']),
        );
    }

    public function test_older_than_twelve_months_goes_but_the_newest_backup_is_never_removed(): void
    {
        $this->assertSame(['2025-11-30 08:00:00'], $this->expired(['2025-11-30 08:00:00', '2025-12-31 08:00:00']));
        $this->assertSame([], $this->expired(['2024-01-01 08:00:00']));
    }

    /** @param list<string> $times */
    private function fakeDrive(array $times, ?string $failure = null): void
    {
        $files = array_map($this->file(...), $times);
        $this->app->instance(DriveBackupLister::class, new class($files) extends DriveBackupLister {
            public function __construct(private array $files) {}
            public function list(GoogleDrive $s, string $folderId): array { return ['files' => $this->files, 'pages' => 1]; }
        });
        $this->app->instance(DriveBackupPruner::class, new class($this->trashed, $failure) extends DriveBackupPruner {
            public function __construct(private \ArrayObject $log, private ?string $failure) {}
            protected function trashOne(GoogleDrive $s, string $id): void
            {
                if ($this->failure) {
                    throw new \Google\Service\Exception($this->failure, 404);
                }
                $this->log[] = $id;
            }
        });
        $this->app->instance(DriveBackupUploader::class, new class extends DriveBackupUploader {
            public function service(string $c): GoogleDrive { return (new \ReflectionClass(GoogleDrive::class))->newInstanceWithoutConstructor(); }
            public function upload(GoogleDrive $s, string $path, string $name, string $folderId): void {}
        });
        $creds = tempnam(sys_get_temp_dir(), 'fakecreds_');
        file_put_contents($creds, '{}');
        $_ENV['GOOGLE_DRIVE_CREDENTIALS'] = $creds;
        $_ENV['GOOGLE_DRIVE_FOLDER_ID'] = 'folder123';
        putenv("GOOGLE_DRIVE_CREDENTIALS={$creds}");
        putenv('GOOGLE_DRIVE_FOLDER_ID=folder123');
        config(['backup.recipients_file' => '/nonexistent/recipients.txt']);
    }

    private function backup(): void
    {
        $gz = tempnam(sys_get_temp_dir(), 'given_');
        file_put_contents($gz, gzencode('-- dump --'));
        $this->artisan('db:backup', ['--file' => $gz])->assertExitCode(0);
        @unlink($gz);
    }

    public function test_after_a_backup_a_few_expired_copies_are_moved_to_trash(): void
    {
        $this->fakeDrive(['2026-11-20 06:00:00', '2026-11-20 17:00:00', '2026-12-10 12:00:00']);

        $this->backup();

        $this->assertSame(['2026-11-20 06:00:00'], $this->trashed->getArrayCopy());
    }

    public function test_a_large_backlog_is_never_trashed_automatically(): void
    {
        config(['backup.prune_batch_limit' => 2]);
        $this->fakeDrive(['2025-01-01 01:00:00', '2025-01-02 01:00:00', '2025-01-03 01:00:00', '2026-12-10 12:00:00']);

        $this->backup();

        $this->assertCount(0, $this->trashed);
    }

    public function test_a_failure_to_remove_is_reported_not_swallowed(): void
    {
        Mail::shouldReceive('raw')->once()->withArgs(fn ($body) => str_contains($body, 'File not found'));
        $this->fakeDrive(['2026-11-20 06:00:00', '2026-11-20 17:00:00', '2026-12-10 12:00:00'], 'File not found');

        $this->backup();
    }

    public function test_the_manual_command_only_lists_until_told_to_apply(): void
    {
        config(['backup.prune_batch_limit' => 1]);
        $this->fakeDrive(['2025-01-01 01:00:00', '2025-01-02 01:00:00', '2026-12-10 12:00:00']);

        $this->artisan('backup:prune')->expectsOutputToContain('Nothing was changed')->assertExitCode(0);
        $this->assertCount(0, $this->trashed);

        $this->artisan('backup:prune', ['--apply' => true])->assertExitCode(0);
        $this->assertCount(2, $this->trashed);
    }
}
