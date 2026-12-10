<?php

namespace App\Services\Backup;

use Google\Client as GoogleClient;
use Google\Http\MediaFileUpload;
use Google\Service\Drive as GoogleDrive;
use Google\Service\Drive\DriveFile;

/**
 * Streams a file to Google Drive with a resumable chunked upload so memory use
 * stays flat (the old multipart upload held the whole ~128 MB file, plus the
 * request body, in PHP memory).
 */
class DriveBackupUploader
{
    public function service(string $credentialsPath): GoogleDrive
    {
        $client = new GoogleClient();
        $client->setAuthConfig($credentialsPath);
        $client->addScope(GoogleDrive::DRIVE);

        return new GoogleDrive($client);
    }

    /** @throws \Throwable on any upload failure */
    public function upload(GoogleDrive $service, string $path, string $name, string $folderId): void
    {
        $client = $service->getClient();
        $chunk  = (int) config('backup.upload_chunk_bytes', 8 * 1024 * 1024);

        $client->setDefer(true);
        try {
            $request = $service->files->create(
                new DriveFile(['name' => $name, 'parents' => [$folderId]]),
                ['supportsAllDrives' => true, 'fields' => 'id,name']
            );

            $media = new MediaFileUpload($client, $request, str_ends_with($name, '.age') ? 'application/octet-stream' : 'application/gzip', null, true, $chunk);
            $media->setFileSize(filesize($path));

            $handle = fopen($path, 'rb');
            $status = false;
            try {
                while (! $status && ! feof($handle)) {
                    $status = $media->nextChunk(fread($handle, $chunk));
                }
            } finally {
                fclose($handle);
            }

            if (! $status) {
                throw new \RuntimeException('Drive upload ended without a completed file');
            }
        } finally {
            $client->setDefer(false);
        }
    }
}
