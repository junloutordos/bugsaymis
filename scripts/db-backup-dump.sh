#!/bin/bash
# Nightly DB backup — started DIRECTLY by cron (see /etc/cron.d/db-backup), NOT by PHP.
#
# Why: in prod, a mysqldump launched from a PHP process (exec/proc_open/schedule:run)
# exits 1 with no output on the full dump, while the identical command from bash works
# (1.6 GB in ~50s). So the dump is done here in bash; PHP is only used afterwards to
# upload the finished file to Google Drive (no process spawning) or to raise the alert.
#
# TLS: the connection to RDS is encrypted AND the server certificate is verified against the Amazon RDS
# CA bundle baked into the image (BACKUP_SSL_CA). A missing bundle is a loud failure, never a silent fall
# back to plaintext. Emergency override only: BACKUP_ALLOW_PLAINTEXT=1 (logged on every run).
#
# Encryption: when scripts/backup-recipients.txt holds an `age1...` public key, the dump is piped straight
# into `age`, so no unencrypted copy is written to disk. See that file for how to restore.
#
# Overridable for tests: BACKUP_MYSQLDUMP_BIN, BACKUP_PHP_BIN, BACKUP_ARTISAN, BACKUP_SSL_CA,
# BACKUP_RECIPIENTS_FILE, BACKUP_AGE_BIN.
set -u -o pipefail
umask 077   # the dump holds the entire database — owner-only from creation

MYSQLDUMP=${BACKUP_MYSQLDUMP_BIN:-mysqldump}
PHP=${BACKUP_PHP_BIN:-php}
ARTISAN=${BACKUP_ARTISAN:-/var/www/artisan}
SSL_CA=${BACKUP_SSL_CA:-/etc/ssl/certs/rds-global-bundle.pem}
RECIPIENTS=${BACKUP_RECIPIENTS_FILE:-$(dirname "$0")/backup-recipients.txt}
AGE=${BACKUP_AGE_BIN:-age}

USER_=${DB_BACKUP_USERNAME:-${DB_USERNAME:-}}
PASS_=${DB_BACKUP_PASSWORD:-${DB_PASSWORD:-}}

OUT=$(mktemp /tmp/backup_dump_XXXXXX)
ERR=$(mktemp /tmp/backup_dump_err_XXXXXX)
CNF=$(mktemp /tmp/backup_dump_cnf_XXXXXX)
cleanup() { rm -f "$OUT" "$ERR" "$CNF"; }
trap cleanup EXIT

# option-file escaping inside double quotes: backslash -> \\ , double quote -> \"
ESC=${PASS_//\\/\\\\}
ESC=${ESC//\"/\\\"}
if [ -s "$SSL_CA" ]; then
    printf '[client]\npassword="%s"\nssl-ca=%s\nssl-verify-server-cert\n' "$ESC" "$SSL_CA" > "$CNF"
elif [ "${BACKUP_ALLOW_PLAINTEXT:-0}" = "1" ]; then
    echo "[$(date -u +%FT%TZ)] db-backup: WARNING BACKUP_ALLOW_PLAINTEXT=1 - dumping WITHOUT TLS (CA bundle $SSL_CA missing)"
    printf '[client]\npassword="%s"\nskip_ssl\n' "$ESC" > "$CNF"
else
    MSG="TLS CA bundle not found at $SSL_CA - refusing to dump over an unverified connection (set BACKUP_ALLOW_PLAINTEXT=1 only as a temporary emergency override)"
    echo "[$(date -u +%FT%TZ)] db-backup: $MSG"
    "$PHP" "$ARTISAN" db:backup --report-failure="$MSG"
    exit 3
fi

echo "[$(date -u +%FT%TZ)] db-backup: dumping ${DB_DATABASE:-?} from ${DB_HOST:-?}"
if grep -qs '^age1' "$RECIPIENTS"; then
    encrypt() { "$AGE" -R "$RECIPIENTS"; }
else
    echo "[$(date -u +%FT%TZ)] db-backup: WARNING this backup is NOT encrypted - no public key in $RECIPIENTS"
    encrypt() { cat; }
fi

"$MYSQLDUMP" --defaults-extra-file="$CNF" --single-transaction --quick \
    -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$USER_" "${DB_DATABASE:-}" 2>>"$ERR" \
    | gzip -c | encrypt 2>>"$ERR" > "$OUT"
STATUS=("${PIPESTATUS[@]}")   # mysqldump, gzip, encrypt

MSG=
if [ "${STATUS[2]}" -ne 0 ]; then
    RC=${STATUS[2]}
    MSG="backup encryption failed: exit ${RC}: $(tail -c 1500 "$ERR" | tr '\n' ' ')"
elif [ "${STATUS[0]}" -ne 0 ]; then
    RC=${STATUS[0]}
    MSG="mysqldump failed: exit ${RC}: $(tail -c 1500 "$ERR" | tr '\n' ' ')"
elif [ "${STATUS[1]}" -ne 0 ]; then
    RC=${STATUS[1]}
    MSG="compressing the dump failed: exit ${RC}"
fi

if [ -n "$MSG" ]; then
    echo "[$(date -u +%FT%TZ)] db-backup: $MSG"
    "$PHP" "$ARTISAN" db:backup --report-failure="$MSG"
    exit "$RC"
fi

echo "[$(date -u +%FT%TZ)] db-backup: dump ok ($(stat -c %s "$OUT" 2>/dev/null || stat -f %z "$OUT") bytes), uploading"
"$PHP" "$ARTISAN" db:backup --file="$OUT"
exit $?
