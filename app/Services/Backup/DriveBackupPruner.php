<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Google\Service\Drive as GoogleDrive;
use Google\Service\Drive\DriveFile;

/**
 * Moves expired backups to the Shared Drive's trash (Drive removes them for good after
 * 30 days). The service account may trash but not permanently delete, so never use delete().
 */
class DriveBackupPruner
{
    /** @return array{total: int, expired: DriveFile[]} */
    public function plan(GoogleDrive $service, string $folderId): array
    {
        $files = app(DriveBackupLister::class)->list($service, $folderId)['files'];

        return ['total' => count($files), 'expired' => app(BackupRetention::class)->expired($files, CarbonImmutable::now())];
    }

    /**
     * @param  DriveFile[]  $files
     * @return array{trashed: int, failed: array<string,string>}  failed = file name => reason
     */
    public function trash(GoogleDrive $service, array $files): array
    {
        $result = ['trashed' => 0, 'failed' => []];
        foreach ($files as $file) {
            try {
                $this->trashOne($service, $file->getId());
                $result['trashed']++;
            } catch (\Throwable $e) {
                $result['failed'][$file->getName()] = $e->getMessage();
            }
        }

        return $result;
    }

    protected function trashOne(GoogleDrive $service, string $id): void
    {
        $service->files->update($id, new DriveFile(['trashed' => true]), ['supportsAllDrives' => true]);
    }
}
