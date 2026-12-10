<?php

return [
    // Comma-separated emails to alert when a DB backup fails or goes stale.
    // Empty = fall back to every active Administrator.
    'alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('BACKUP_ALERT_EMAILS', ''))))),

    // Binary used for dumps (overridable in tests).
    'mysqldump_bin' => env('BACKUP_MYSQLDUMP_BIN', 'mysqldump'),

    // CA bundle used to verify the RDS server certificate (baked into the image).
    'ssl_ca' => env('BACKUP_SSL_CA', '/etc/ssl/certs/rds-global-bundle.pem'),

    // Resumable upload chunk size (bytes). Must be a multiple of 256 KiB.
    'upload_chunk_bytes' => 8 * 1024 * 1024,

    // Public keys (`age1...`) that backups are encrypted to. No key in the file = backups are not encrypted.
    'recipients_file' => env('BACKUP_RECIPIENTS_FILE', base_path('scripts/backup-recipients.txt')),

    // Keep every copy for `all_days`, then the last of each day, then the last of each month.
    'retention' => ['all_days' => 7, 'daily_days' => 30, 'monthly_months' => 12],

    // After a backup, at most this many expired copies are trashed automatically; more waits for `backup:prune`.
    'prune_batch_limit' => 20,

    // Don't re-send the same alert more often than this (hours).
    'alert_dedupe_hours' => 5,
];
