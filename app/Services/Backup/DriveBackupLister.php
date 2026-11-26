<?php

namespace App\Services\Backup;

use Google\Service\Drive as GoogleDrive;

/**
 * Lists the backup files in the Drive backup folder, oldest first.
 *
 * Drive can return an EMPTY page together with a nextPageToken for `name contains` queries
 * (seen on shared drives, worst with a tiny pageSize), so a single page can never be trusted:
 * always follow nextPageToken to the end. Folders are excluded - "Atlas Sentinel Device Backups"
 * also contains 'backup_' and must never be a candidate for pruning.
 */
class DriveBackupLister
{
    const PAGE_SIZE = 100;
    const MAX_PAGES = 50; // safety stop: 5000 files

    /**
     * @return array{files: \Google\Service\Drive\DriveFile[], pages: int}
     */
    public function list(GoogleDrive $service, string $folderId): array
    {
        $files     = [];
        $pageToken = null;
        $pages     = 0;

        do {
            $params = [
                'q'                         => "'{$folderId}' in parents and name contains 'backup_' and trashed = false and mimeType != 'application/vnd.google-apps.folder'",
                'fields'                    => 'nextPageToken,files(id,name,createdTime)',
                'orderBy'                   => 'createdTime',
                'pageSize'                  => self::PAGE_SIZE,
                'includeItemsFromAllDrives' => true,
                'supportsAllDrives'         => true,
            ];
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $response  = $service->files->listFiles($params);
            $pages++;
            foreach ($response->getFiles() as $file) {
                $files[] = $file;
            }
            $pageToken = $response->getNextPageToken();
        } while ($pageToken && $pages < self::MAX_PAGES);

        return ['files' => $files, 'pages' => $pages];
    }
}
