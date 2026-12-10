<?php

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupAlert;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\DriveBackupUploader;
use Google\Service\Drive as GoogleDrive;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BackupDatabaseTest extends TestCase
{
    private string $stub;
    private string $creds;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['backup.alert_emails' => ['ops@example.test']]);
        config(['backup.recipients_file' => '/nonexistent/recipients.txt']);

        $this->stub  = tempnam(sys_get_temp_dir(), 'fakedump_');
        $this->creds = tempnam(sys_get_temp_dir(), 'fakecreds_');
        file_put_contents($this->creds, '{}');
        putenv('GOOGLE_DRIVE_CREDENTIALS=' . $this->creds);
        putenv('GOOGLE_DRIVE_FOLDER_ID=folder123');
        $_ENV['GOOGLE_DRIVE_CREDENTIALS'] = $this->creds;
        $_ENV['GOOGLE_DRIVE_FOLDER_ID']   = 'folder123';
    }

    protected function tearDown(): void
    {
        @unlink($this->stub);
        @unlink($this->creds);
        putenv('GOOGLE_DRIVE_CREDENTIALS');
        putenv('GOOGLE_DRIVE_FOLDER_ID');
        unset($_ENV['GOOGLE_DRIVE_CREDENTIALS'], $_ENV['GOOGLE_DRIVE_FOLDER_ID']);
        parent::tearDown();
    }

    private function fakeMysqldump(string $body): void
    {
        file_put_contents($this->stub, "#!/bin/bash\n" . $body);
        chmod($this->stub, 0755);
        config(['backup.mysqldump_bin' => $this->stub]);
    }

    private function dbArgs(): array
    {
        return ['host' => 'h', 'port' => '3306', 'user' => 'u', 'password' => 'p"a\\ss', 'database' => 'd'];
    }

    public function test_dumper_gzips_stdout_on_success(): void
    {
        $this->fakeMysqldump("echo 'CREATE TABLE t(id int);'\n");
        $out = sys_get_temp_dir() . '/dump_ok_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertStringContainsString('CREATE TABLE', gzdecode(file_get_contents($out)));
        @unlink($out);
    }

    public function test_dump_output_file_is_owner_only(): void
    {
        $this->fakeMysqldump("echo 'x'\n");
        $out = sys_get_temp_dir() . '/dump_mode_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($out)), -4));
        @unlink($out);
    }

    public function test_dumper_reports_real_stderr_when_mysqldump_fails(): void
    {
        $this->fakeMysqldump("echo 'mysqldump: Got error: 1045: Access denied' >&2\nexit 2\n");
        $out = sys_get_temp_dir() . '/dump_fail_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Access denied', $r['error']);
        $this->assertStringContainsString('exit 2', $r['error']);
        @unlink($out);
    }

    public function test_dumper_reports_silent_failure_instead_of_empty_message(): void
    {
        $this->fakeMysqldump("exit 1\n");
        $out = sys_get_temp_dir() . '/dump_silent_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('exit 1', $r['error']);
        $this->assertStringContainsString('no error output', $r['error']);
        @unlink($out);
    }

    public function test_dumper_writes_escaped_password_to_a_private_cnf_and_removes_it(): void
    {
        $this->fakeMysqldump(<<<'SH'
CNF="${1#--defaults-extra-file=}"
grep -qF 'password="p\"a\\ss"' "$CNF" || { echo "bad cnf: $(cat "$CNF")" >&2; exit 9; }
[ "$(stat -c %a "$CNF" 2>/dev/null || stat -f %Lp "$CNF")" = "600" ] || { echo "bad mode" >&2; exit 8; }
echo ok
SH);
        $before = glob(sys_get_temp_dir() . '/mysqldump_*');
        $out    = sys_get_temp_dir() . '/dump_cnf_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(count($before), count(glob(sys_get_temp_dir() . '/mysqldump_*')), 'cnf/err temp files must be removed');
        @unlink($out);
    }

    public function test_command_fails_loudly_and_emails_when_dump_fails(): void
    {
        Mail::shouldReceive('raw')->once()->withArgs(fn ($body) => str_contains($body, 'boom from mysqldump'));
        $this->fakeMysqldump("echo 'boom from mysqldump' >&2\nexit 3\n");
        $this->app->instance(DriveBackupUploader::class, new class extends DriveBackupUploader {
            public function service(string $c): GoogleDrive { throw new \LogicException('must not upload'); }
        });

        $this->artisan('db:backup')->expectsOutputToContain('boom from mysqldump')->assertExitCode(1);

    }

    public function test_command_succeeds_and_uploads_the_gz_file(): void
    {
        $this->fakeMysqldump("echo 'SELECT 1;'\n");
        $uploaded = new \ArrayObject();
        $this->app->instance(DriveBackupUploader::class, new class($uploaded) extends DriveBackupUploader {
            public function __construct(private \ArrayObject $log) {}
            public function service(string $c): GoogleDrive { return (new \ReflectionClass(GoogleDrive::class))->newInstanceWithoutConstructor(); }
            public function upload(GoogleDrive $s, string $path, string $name, string $folderId): void
            {
                $this->log['name'] = $name; $this->log['folder'] = $folderId;
                $this->log['content'] = gzdecode(file_get_contents($path));
            }
        });

        // pruning needs a real Drive service; it is housekeeping and must not fail the backup
        $this->artisan('db:backup')->assertExitCode(0);

        $this->assertStringEndsWith('.sql.gz', $uploaded['name']);
        $this->assertSame('folder123', $uploaded['folder']);
        $this->assertStringContainsString('SELECT 1;', $uploaded['content']);
        $this->assertEmpty(glob(sys_get_temp_dir() . '/backup_*'), 'temp backup file must be cleaned up');
    }

    public function test_command_fails_when_drive_is_not_configured(): void
    {
        putenv('GOOGLE_DRIVE_FOLDER_ID');
        unset($_ENV['GOOGLE_DRIVE_FOLDER_ID']);

        $this->artisan('db:backup')->expectsOutputToContain('not configured')->assertExitCode(1);
    }

    public function test_alert_is_deduplicated(): void
    {
        Mail::shouldReceive('raw')->once();

        BackupAlert::send('Database backup FAILED', 'x');
        BackupAlert::send('Database backup FAILED', 'x');
        $this->addToAssertionCount(1);
    }

    public function test_report_failure_option_only_alerts(): void
    {
        Mail::shouldReceive('raw')->once()->withArgs(fn ($body) => str_contains($body, 'mysqldump failed: exit 2'));

        $this->artisan('db:backup', ['--report-failure' => 'mysqldump failed: exit 2: Access denied'])
            ->expectsOutputToContain('Access denied')
            ->assertExitCode(1);
    }

    public function test_file_option_uploads_the_given_file_and_leaves_it_for_the_script(): void
    {
        $gz = tempnam(sys_get_temp_dir(), 'given_') . '.gz';
        file_put_contents($gz, gzencode('-- dump --'));
        $seen = new \ArrayObject();
        $this->app->instance(DriveBackupUploader::class, new class($seen) extends DriveBackupUploader {
            public function __construct(private \ArrayObject $log) {}
            public function service(string $c): GoogleDrive { return (new \ReflectionClass(GoogleDrive::class))->newInstanceWithoutConstructor(); }
            public function upload(GoogleDrive $s, string $path, string $name, string $folderId): void
            {
                $this->log['path'] = $path;
                $this->log['content'] = gzdecode(file_get_contents($path));
            }
        });

        $this->artisan('db:backup', ['--file' => $gz])->assertExitCode(0);

        $this->assertSame($gz, $seen['path']);
        $this->assertSame('-- dump --', $seen['content']);
        $this->assertFileExists($gz, 'the caller owns a --file input; the command must not delete it');
        @unlink($gz);
    }

    public function test_file_option_fails_loudly_when_the_file_is_missing(): void
    {
        Mail::shouldReceive('raw')->once();

        $this->artisan('db:backup', ['--file' => '/tmp/does-not-exist.gz'])->assertExitCode(1);
    }

    private function caFile(): string
    {
        $ca = tempnam(sys_get_temp_dir(), 'fakeca_');
        file_put_contents($ca, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");

        return $ca;
    }

    private function runScript(array $env): array
    {
        $env += ['BACKUP_SSL_CA' => $this->caFile(), 'BACKUP_RECIPIENTS_FILE' => '/nonexistent/recipients.txt'];
        $script = base_path('scripts/db-backup-dump.sh');
        $pre = '';
        foreach ($env as $k => $v) {
            $pre .= $k . '=' . escapeshellarg($v) . ' ';
        }
        exec($pre . 'bash ' . escapeshellarg($script) . ' 2>&1', $out, $rc);

        return [$rc, implode("\n", $out)];
    }

    private function fakePhp(string $log): string
    {
        $php = tempnam(sys_get_temp_dir(), 'fakephp_');
        file_put_contents($php, "#!/bin/bash\n"
            . "echo \"ARGS: \$*\" >> " . escapeshellarg($log) . "\n"
            . "for a in \"\$@\"; do case \"\$a\" in --file=*) f=\"\${a#--file=}\"; echo \"MODE: \$(stat -c %a \"\$f\" 2>/dev/null || stat -f %Lp \"\$f\")\" >> " . escapeshellarg($log) . "; echo \"CONTENT: \$(gzip -dc \"\$f\")\" >> " . escapeshellarg($log) . "; esac; done\n");
        chmod($php, 0755);

        return $php;
    }

    public function test_script_dumps_in_bash_then_hands_a_private_valid_gz_to_artisan(): void
    {
        $this->fakeMysqldump(<<<'SH'
CNF="${1#--defaults-extra-file=}"
grep -qF 'password="p\"a\\ss"' "$CNF" || { echo "bad cnf: $(cat "$CNF")" >&2; exit 9; }
echo "CREATE TABLE ok;"
SH);
        $log = tempnam(sys_get_temp_dir(), 'phplog_');
        $php = $this->fakePhp($log);

        [$rc, $out] = $this->runScript([
            'BACKUP_MYSQLDUMP_BIN' => $this->stub, 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'DB_HOST' => 'h', 'DB_PORT' => '3306', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'p"a\\ss', 'DB_DATABASE' => 'd',
        ]);

        $seen = file_get_contents($log);
        $this->assertSame(0, $rc, $out . $seen);
        $this->assertStringContainsString('db:backup --file=/tmp/backup_dump_', $seen);
        $this->assertStringContainsString('MODE: 600', $seen);
        $this->assertStringContainsString('CONTENT: CREATE TABLE ok;', $seen);
        $this->assertEmpty(glob(sys_get_temp_dir() . '/backup_dump_*'), 'script must clean up its temp files');
        @unlink($log); @unlink($php);
    }

    public function test_script_reports_the_real_mysqldump_error_to_artisan_and_exits_nonzero(): void
    {
        $this->fakeMysqldump("echo 'mysqldump: Got error: 1045: Access denied' >&2\nexit 2\n");
        $log = tempnam(sys_get_temp_dir(), 'phplog_');
        $php = $this->fakePhp($log);

        [$rc, $out] = $this->runScript([
            'BACKUP_MYSQLDUMP_BIN' => $this->stub, 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'DB_HOST' => 'h', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'x', 'DB_DATABASE' => 'd',
        ]);

        $seen = file_get_contents($log);
        $this->assertNotSame(0, $rc);
        $this->assertStringContainsString('--report-failure=mysqldump failed: exit 2:', $seen);
        $this->assertStringContainsString('Access denied', $seen);
        $this->assertStringNotContainsString('--file=', $seen);
        $this->assertEmpty(glob(sys_get_temp_dir() . '/backup_dump_*'));
        @unlink($log); @unlink($php);
    }

    public function test_script_uses_verified_tls_with_the_ca_bundle_and_never_skip_ssl(): void
    {
        $ca = $this->caFile();
        $this->fakeMysqldump(<<<'SH'
CNF="${1#--defaults-extra-file=}"
grep -q '^ssl-verify-server-cert$' "$CNF" || { echo "no verify: $(cat "$CNF")" >&2; exit 9; }
grep -q "^ssl-ca=$EXPECT_CA\$" "$CNF" || { echo "no ca: $(cat "$CNF")" >&2; exit 8; }
grep -qi 'skip.ssl' "$CNF" && { echo "skip_ssl present" >&2; exit 7; }
echo ok
SH);
        $log = tempnam(sys_get_temp_dir(), 'phplog_');
        $php = $this->fakePhp($log);

        [$rc, $out] = $this->runScript([
            'BACKUP_MYSQLDUMP_BIN' => $this->stub, 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'BACKUP_SSL_CA' => $ca, 'EXPECT_CA' => $ca,
            'DB_HOST' => 'h', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'x', 'DB_DATABASE' => 'd',
        ]);

        $this->assertSame(0, $rc, $out . file_get_contents($log));
        $this->assertStringContainsString('--file=', file_get_contents($log));
        @unlink($log); @unlink($php); @unlink($ca);
    }

    public function test_script_refuses_to_dump_without_a_ca_bundle_and_alerts(): void
    {
        $this->fakeMysqldump("echo should-not-run >&2\nexit 5\n");
        $log = tempnam(sys_get_temp_dir(), 'phplog_');
        $php = $this->fakePhp($log);

        [$rc] = $this->runScript([
            'BACKUP_MYSQLDUMP_BIN' => $this->stub, 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'BACKUP_SSL_CA' => '/nonexistent/ca.pem',
            'DB_HOST' => 'h', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'x', 'DB_DATABASE' => 'd',
        ]);

        $seen = file_get_contents($log);
        $this->assertSame(3, $rc);
        $this->assertStringContainsString('--report-failure=TLS CA bundle not found', $seen);
        $this->assertStringNotContainsString('should-not-run', $seen);
        @unlink($log); @unlink($php);
    }

    public function test_script_plaintext_requires_the_explicit_override(): void
    {
        $this->fakeMysqldump(<<<'SH'
CNF="${1#--defaults-extra-file=}"
grep -q '^skip_ssl$' "$CNF" || { echo "expected skip_ssl" >&2; exit 9; }
echo ok
SH);
        $log = tempnam(sys_get_temp_dir(), 'phplog_');
        $php = $this->fakePhp($log);

        [$rc, $out] = $this->runScript([
            'BACKUP_MYSQLDUMP_BIN' => $this->stub, 'BACKUP_PHP_BIN' => $php, 'BACKUP_ARTISAN' => 'artisan',
            'BACKUP_SSL_CA' => '/nonexistent/ca.pem', 'BACKUP_ALLOW_PLAINTEXT' => '1',
            'DB_HOST' => 'h', 'DB_USERNAME' => 'u', 'DB_PASSWORD' => 'x', 'DB_DATABASE' => 'd',
        ]);

        $this->assertSame(0, $rc, $out);
        $this->assertStringContainsString('WARNING BACKUP_ALLOW_PLAINTEXT=1', $out);
        @unlink($log); @unlink($php);
    }

    public function test_dumper_verifies_tls_when_the_ca_bundle_exists(): void
    {
        $ca = $this->caFile();
        config(['backup.ssl_ca' => $ca]);
        $this->fakeMysqldump(<<<'SH'
CNF="${1#--defaults-extra-file=}"
grep -q '^ssl-verify-server-cert$' "$CNF" && grep -q '^ssl-ca=' "$CNF" && ! grep -qi 'skip.ssl' "$CNF" || { echo "bad tls cnf: $(cat "$CNF")" >&2; exit 9; }
echo ok
SH);
        $out = sys_get_temp_dir() . '/dump_tls_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertTrue($r['ok'], $r['error']);
        @unlink($out); @unlink($ca);
    }

    public function test_dumper_refuses_plaintext_in_production_without_a_ca_bundle(): void
    {
        config(['backup.ssl_ca' => '/nonexistent/ca.pem']);
        $this->app->detectEnvironment(fn () => 'production');
        $this->fakeMysqldump("echo should-not-run >&2\nexit 5\n");
        $out = sys_get_temp_dir() . '/dump_prod_' . uniqid() . '.gz';

        $r = (new DatabaseDumper())->dump($out, $this->dbArgs());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('TLS CA bundle not found', $r['error']);
        $this->assertStringNotContainsString('should-not-run', $r['error']);
    }
}
