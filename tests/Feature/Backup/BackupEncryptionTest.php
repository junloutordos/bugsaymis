<?php

namespace Tests\Feature\Backup;

use App\Services\Backup\DriveBackupUploader;
use Google\Service\Drive as GoogleDrive;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Once a recipient public key is configured, nothing unencrypted may leave the server. */
class BackupEncryptionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! trim((string) shell_exec('command -v age'))) {
            $this->markTestSkipped('age is not installed here');
        }
        Cache::flush();
        $this->dir = sys_get_temp_dir().'/bkenc_'.uniqid();
        mkdir($this->dir, 0700);
        exec("age-keygen -o {$this->dir}/key.txt 2>/dev/null; age-keygen -y {$this->dir}/key.txt > {$this->dir}/recipients.txt");
        file_put_contents("{$this->dir}/creds.json", '{}');
        $_ENV['GOOGLE_DRIVE_CREDENTIALS'] = "{$this->dir}/creds.json";
        $_ENV['GOOGLE_DRIVE_FOLDER_ID'] = 'folder123';
        putenv("GOOGLE_DRIVE_CREDENTIALS={$this->dir}/creds.json");
        putenv('GOOGLE_DRIVE_FOLDER_ID=folder123');
        config(['backup.alert_emails' => ['ops@example.test'], 'backup.recipients_file' => "{$this->dir}/recipients.txt"]);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
        putenv('GOOGLE_DRIVE_CREDENTIALS');
        putenv('GOOGLE_DRIVE_FOLDER_ID');
        unset($_ENV['GOOGLE_DRIVE_CREDENTIALS'], $_ENV['GOOGLE_DRIVE_FOLDER_ID']);
        parent::tearDown();
    }

    private function stub(string $name, string $body): string
    {
        file_put_contents("{$this->dir}/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/{$name}", 0755);

        return "{$this->dir}/{$name}";
    }

    /** Runs the real dump script with a fake mysqldump and a fake artisan that records what it is given. */
    private function runScript(array $env = [], string $dump = "echo 'CREATE TABLE secret_rows;'"): array
    {
        file_put_contents("{$this->dir}/ca.pem", 'x');
        $php = $this->stub('php', "echo \"ARGS: \$*\" >> {$this->dir}/log\n"
            ."for a in \"\$@\"; do case \"\$a\" in --file=*) cp \"\${a#--file=}\" {$this->dir}/handed;; esac; done");
        $env += [
            'BACKUP_MYSQLDUMP_BIN' => $this->stub('mysqldump', $dump), 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'BACKUP_SSL_CA' => "{$this->dir}/ca.pem", 'BACKUP_RECIPIENTS_FILE' => "{$this->dir}/recipients.txt",
            'DB_HOST' => 'h', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'x', 'DB_DATABASE' => 'd',
        ];
        $pre = '';
        foreach ($env as $k => $v) {
            $pre .= $k.'='.escapeshellarg($v).' ';
        }
        exec($pre.'bash '.escapeshellarg(base_path('scripts/db-backup-dump.sh')).' 2>&1', $out, $rc);

        return [$rc, implode("\n", $out), (string) @file_get_contents("{$this->dir}/log")];
    }

    public function test_the_script_hands_over_only_an_encrypted_file_that_the_private_key_restores(): void
    {
        [$rc, $out] = $this->runScript();

        $this->assertSame(0, $rc, $out);
        $handed = file_get_contents("{$this->dir}/handed");
        $this->assertStringStartsWith('age-encryption.org/v1', $handed);
        $this->assertStringContainsString('CREATE TABLE secret_rows;', (string) shell_exec("age -d -i {$this->dir}/key.txt {$this->dir}/handed | gunzip"));
    }

    public function test_a_dump_failure_is_still_reported_when_encrypting(): void
    {
        [$rc, , $log] = $this->runScript([], "echo 'Access denied' >&2\nexit 2");

        $this->assertNotSame(0, $rc);
        $this->assertStringContainsString('--report-failure=mysqldump failed: exit 2:', $log);
        $this->assertStringContainsString('Access denied', $log);
        $this->assertStringNotContainsString('--file=', $log);
    }

    public function test_an_encryption_failure_uploads_nothing_and_alerts(): void
    {
        [$rc, , $log] = $this->runScript(['BACKUP_AGE_BIN' => '/nonexistent/age']);

        $this->assertNotSame(0, $rc);
        $this->assertStringContainsString('--report-failure=backup encryption failed', $log);
        $this->assertStringNotContainsString('--file=', $log);
    }

    public function test_without_a_recipient_the_script_warns_that_the_backup_is_not_encrypted(): void
    {
        [$rc, $out] = $this->runScript(['BACKUP_RECIPIENTS_FILE' => '/nonexistent/recipients.txt']);

        $this->assertSame(0, $rc, $out);
        $this->assertStringContainsString('NOT encrypted', $out);
    }

    private function recordUploads(): \ArrayObject
    {
        $seen = new \ArrayObject();
        $this->app->instance(DriveBackupUploader::class, new class($seen) extends DriveBackupUploader {
            public function __construct(private \ArrayObject $log) {}
            public function service(string $c): GoogleDrive { return (new \ReflectionClass(GoogleDrive::class))->newInstanceWithoutConstructor(); }
            public function upload(GoogleDrive $s, string $path, string $name, string $folderId): void { $this->log['name'] = $name; }
        });

        return $seen;
    }

    public function test_an_encrypted_file_is_named_as_such(): void
    {
        $seen = $this->recordUploads();
        $this->runScript();

        $this->artisan('db:backup', ['--file' => "{$this->dir}/handed"])->assertExitCode(0);

        $this->assertStringEndsWith('.sql.gz.age', $seen['name']);
    }

    public function test_an_unencrypted_file_is_refused(): void
    {
        $seen = $this->recordUploads();
        Mail::shouldReceive('raw')->once();
        file_put_contents("{$this->dir}/plain.gz", gzencode(str_repeat('-- dump --', 50)));

        $this->artisan('db:backup', ['--file' => "{$this->dir}/plain.gz"])->expectsOutputToContain('unencrypted')->assertExitCode(1);

        $this->assertArrayNotHasKey('name', $seen);
    }

    public function test_every_committed_key_is_a_type_the_server_can_encrypt_to(): void
    {
        $keys = preg_grep('/^\s*(#|$)/', file(base_path('scripts/backup-recipients.txt'), FILE_IGNORE_NEW_LINES), PREG_GREP_INVERT);

        // The image's age cannot use post-quantum (age1pq1...) keys, which newer age-keygen makes by default.
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^age1[02-9ac-hj-np-z]{58}$/', $key);
        }
        $this->addToAssertionCount(1);
    }
}
