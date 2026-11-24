#!/bin/bash
# Nightly DB backup — started DIRECTLY by cron (see /etc/cron.d/db-backup), NOT by PHP.
#
# Why: in prod, a mysqldump launched from a PHP process (exec/proc_open/schedule:run)
# exits 1 with no output on the full dump, while the identical command from bash works
# (1.6 GB in ~50s). So the dump is done here in bash; PHP is only used afterwards to
# upload the finished file to Google Drive (no process spawning) or to raise the alert.
#
# Overridable for tests: BACKUP_MYSQLDUMP_BIN, BACKUP_PHP_BIN, BACKUP_ARTISAN.
set -u -o pipefail
umask 077   # the dump holds the entire database — owner-only from creation

MYSQLDUMP=${BACKUP_MYSQLDUMP_BIN:-mysqldump}
PHP=${BACKUP_PHP_BIN:-php}
ARTISAN=${BACKUP_ARTISAN:-/var/www/artisan}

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
printf '[client]\npassword="%s"\nskip_ssl\n' "$ESC" > "$CNF"

echo "[$(date -u +%FT%TZ)] db-backup: dumping ${DB_DATABASE:-?} from ${DB_HOST:-?}"
"$MYSQLDUMP" --defaults-extra-file="$CNF" --single-transaction --quick \
    -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$USER_" "${DB_DATABASE:-}" 2>"$ERR" | gzip -c > "$OUT"
RC=$?

if [ "$RC" -ne 0 ]; then
    MSG="mysqldump failed: exit ${RC}: $(tail -c 1500 "$ERR" | tr '\n' ' ')"
    echo "[$(date -u +%FT%TZ)] db-backup: $MSG"
    "$PHP" "$ARTISAN" db:backup --report-failure="$MSG"
    exit "$RC"
fi

echo "[$(date -u +%FT%TZ)] db-backup: dump ok ($(stat -c %s "$OUT" 2>/dev/null || stat -f %z "$OUT") bytes), uploading"
"$PHP" "$ARTISAN" db:backup --file="$OUT"
exit $?
