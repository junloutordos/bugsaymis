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

    // Don't re-send the same alert more often than this (hours).
    'alert_dedupe_hours' => 5,
];
