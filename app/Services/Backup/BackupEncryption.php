<?php

namespace App\Services\Backup;

/**
 * Backups are encrypted by scripts/db-backup-dump.sh with `age` to the public keys in the
 * recipients file; the server never holds a private key.
 */
class BackupEncryption
{
    public function required(): bool
    {
        $file = (string) config('backup.recipients_file');

        return is_file($file) && preg_match('/^age1/m', (string) file_get_contents($file)) === 1;
    }

    public function isEncrypted(string $path): bool
    {
        return is_file($path) && file_get_contents($path, false, null, 0, 21) === 'age-encryption.org/v1';
    }
}
