<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupAlert;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\DriveBackupPruner;
use App\Services\Backup\DriveBackupUploader;
use Google\Service\Drive as GoogleDrive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackupDatabase extends Command
{
    protected $signature   = 'db:backup
        {--file= : Upload an already-made backup (.sql.gz, age-encrypted or not) from scripts/db-backup-dump.sh instead of dumping}
        {--report-failure= : Only raise the failure alert with this message (used by scripts/db-backup-dump.sh)}';
    protected $description = 'Dump the database (gzip) to a temp file and upload it to Google Drive (no local copy retained)';

    public function handle(DatabaseDumper $dumper, DriveBackupUploader $uploader): int
    {
        if ($failure = $this->option('report-failure')) {
            return $this->reportFailure((string) $failure);
        }

        $name    = 'backup_' . now()->format('Y-m-d_H-i-s') . '.sql.gz';
        $given   = $this->option('file');
        $tmpGz   = $given ?: sys_get_temp_dir() . '/' . $name . '.' . bin2hex(random_bytes(4));

        $credentialsPath = env('GOOGLE_DRIVE_CREDENTIALS');
        $folderId        = env('GOOGLE_DRIVE_FOLDER_ID');

        try {
            if (! $credentialsPath || ! $folderId || ! file_exists($credentialsPath)) {
                return $this->reportFailure('Drive credentials or folder are not configured on this host — no offsite backup was made.');
            }

            // In prod the scheduler runs scripts/db-backup-dump.sh (bash), which dumps and then calls us with
            // --file: a mysqldump launched from PHP exits 1 silently there, so PHP only uploads.
            $result = $given ? ['ok' => is_file($tmpGz), 'error' => "backup file {$tmpGz} does not exist"] : $dumper->dump($tmpGz, [
                'host'     => (string) config('database.connections.mysql.host', '127.0.0.1'),
                'port'     => (string) config('database.connections.mysql.port', '3306'),
                'user'     => (string) env('DB_BACKUP_USERNAME', config('database.connections.mysql.username')),
                'password' => (string) env('DB_BACKUP_PASSWORD', config('database.connections.mysql.password')),
                'database' => (string) config('database.connections.mysql.database'),
            ]);

            if (! $result['ok']) {
                return $this->reportFailure('mysqldump failed — ' . $result['error']);
            }

            $encryption = app(BackupEncryption::class);
            if ($encryption->isEncrypted($tmpGz)) {
                $name .= '.age';
            } elseif ($encryption->required()) {
                return $this->reportFailure('Refusing to upload an unencrypted backup: an encryption key is configured. Run scripts/db-backup-dump.sh.');
            }

            $bytes  = (int) @filesize($tmpGz);
            $sizeMb = round($bytes / 1024 / 1024, 2);
            if ($bytes <= 20) { // gzip of empty input is exactly 20 bytes
                return $this->reportFailure('mysqldump produced an empty backup file.');
            }
            $this->info("Backup ready: {$name} ({$sizeMb} MB)");
            Log::info("Database backup created: {$name} ({$sizeMb} MB)");

            try {
                $service = $uploader->service($credentialsPath);
                $uploader->upload($service, $tmpGz, $name, $folderId);
            } catch (\Throwable $e) {
                return $this->reportFailure('Google Drive upload failed — ' . $e->getMessage());
            }

            $this->info("Uploaded to Google Drive: {$name}");
            Log::info("Backup uploaded to Google Drive: {$name}");

            $this->prune($service, $folderId);

            return self::SUCCESS;
        } finally {
            if (! $given) { // a file handed to us belongs to the caller (the script removes it)
                @unlink($tmpGz);
            }
        }
    }

    /** Report loudly: console, default log, security log and an email to the responsible people. */
    private function reportFailure(string $message): int
    {
        $this->error('Backup failed: ' . $message);
        Log::error('Database backup failed: ' . $message);
        Log::channel('security')->error('Database backup failed', ['error' => $message]);
        BackupAlert::send('Database backup FAILED', "The scheduled database backup did not complete.\n\n{$message}");

        return self::FAILURE;
    }

    /**
     * Retention is housekeeping: the backup itself has succeeded, so this never fails the run.
     * A large backlog is left for a person to review with `backup:prune`.
     */
    private function prune(GoogleDrive $service, string $folderId): void
    {
        try {
            $pruner = app(DriveBackupPruner::class);
            $expired = $pruner->plan($service, $folderId)['expired'];

            if (count($expired) > (int) config('backup.prune_batch_limit', 20)) {
                Log::warning(count($expired).' old Drive backups are past their keeping period. Review them with: php artisan backup:prune');

                return;
            }

            $result = $pruner->trash($service, $expired);
            if ($result['trashed']) {
                Log::info("Drive backups moved to trash: {$result['trashed']}");
            }
            if ($result['failed'] !== []) {
                $this->warnPruneFailed(count($result['failed']).' could not be moved to the trash. First error: '.reset($result['failed']));
            }
        } catch (\Throwable $e) {
            $this->warnPruneFailed($e->getMessage());
        }
    }

    private function warnPruneFailed(string $reason): void
    {
        Log::warning('Drive backup pruning failed: '.$reason);
        BackupAlert::send('Old database backups were not removed', "Today's backup was made, but old copies could not be removed from Google Drive.\n\n{$reason}");
    }
}
