---
name: backend-ops-notes
description: Mail (Gmail SMTP) config and DB backup cron gotchas. Use when working on mail sending, the BackupDatabase command, or BackupVerify.
---

## Mail
- Provider: Gmail SMTP (`smtp.gmail.com:587`, TLS)
- From: `portal@crc.pshs.edu.ph` / `PSHS-CRC MIS`
- Credentials stored in SSM Parameter Store (`/crcmis/prod/MAIL_*`)
- App password (not Google account password) — 16-character app-specific password

## DB Backup (Cron)
- Runs via cron inside the container (supervisord manages cron service)
- `DatabaseDumper` runs `bash -o pipefail`: `mysqldump --single-transaction | gzip` via `exec()` — do NOT disable `exec` in PHP; stderr goes to its own temp file so the real error is reported (old code put it inside the dump and lost it)
- Dumps to `sys_get_temp_dir()` temp file (cleaned in `finally`) — no `storage_path` local copy
- Compressed backup is ~128 MB (1.6 GB raw), uploaded to the Google Shared Drive via resumable chunked upload (`DriveBackupUploader`, 8 MB chunks) — never load the file into memory
- Any failure (dump, upload, missing creds) returns FAILURE, logs to default+security channels and emails `BACKUP_ALERT_EMAILS` (fallback: active Administrators), deduped 5h (`BackupAlert`); `backup:verify` also emails when the newest Drive backup is >25h old
- Dockerfile pins `php:8.4.27-fpm-trixie`; the dump client is MariaDB 11.8 (`default-mysql-client`) and needs `skip_ssl` in the cnf for RDS's self-signed cert
- Scheduler runs ONLY on the crcmis-prod-worker task (no ECS exec enabled there); cron output goes to /dev/null
- Google credentials fetched from Secrets Manager at container startup
- `BackupVerify` command checks Google Drive for a backup within the last 25h (no local files to check)
- Schedule lives in `routes/console.php` (canonical); `app/Console/Kernel.php` must not duplicate entries
- Windows: 06:00 PHT (backup), 06:30 PHT (verify) — added May 2026
