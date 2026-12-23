#!/usr/bin/env bash
#
# STORE SYRIA -- ONE BACKUP OF THE DATABASE AND, FOR A NIGHTLY RUN, OF THE FILES PEOPLE UPLOADED.
#
#   ./deployment/backup.sh                    database and files, for cron
#   FILES=0 ./deployment/backup.sh <label>    database only; what deploy.sh runs before an update
#
# The last line it prints is the path of the database dump. It exits non-zero unless every file it made was
# read back.
#
# It reads the database and never writes to it. It deletes nothing but its own nightly files, and only after a
# new nightly backup is complete (KEEP_DAYS, default 14; 0 keeps everything).
#
# NOT IN THE BACKUP: `.env`. The backup holds people's personal data and `.env` holds the keys to it, so they
# must not lie side by side. Without APP_KEY and KYC_DOCUMENT_KEY a restored database cannot be fully read:
# keep a copy of `.env` in a password manager, today and after every change to it.
#
# A BACKUP ON THE SAME DISK IS NOT ENOUGH. Copy $BACKUP_DIR to another machine; this script does not.
#
# ENVIRONMENT
#   APP_DIR     default: the repository this script lives in
#   BACKUP_DIR  default /var/backups/storesyria
#
set -Eeuo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=deployment/lib.sh
source "$HERE/lib.sh"

APP_DIR="${APP_DIR:-$(dirname "$HERE")}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/storesyria}"
LABEL="${1:-nightly}"
FILES="${FILES:-1}"
KEEP_DAYS="${KEEP_DAYS:-14}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

UNFINISHED=()
stop() { printf '\nBACKUP FAILED: %s\n' "$*" >&2; rm -f -- "${UNFINISHED[@]}"; exit 1; }
trap 'stop "line $LINENO"' ERR

[[ "$LABEL" =~ ^[A-Za-z0-9._-]+$ ]] || stop "the label may hold letters, digits, dot, dash and underscore only"
[[ "$KEEP_DAYS" =~ ^[0-9]+$ ]] || stop "KEEP_DAYS must be a number"
cd "$APP_DIR" || stop "no such folder: $APP_DIR"
[[ -f .env ]] || stop "no .env in $APP_DIR"

# The document root is this repository, so a backup inside it could be downloaded.
case "$(realpath -m "$BACKUP_DIR")/" in
  "$(pwd -P)"/*) stop "BACKUP_DIR is inside the application, which the web server serves" ;;
esac
mkdir -p "$BACKUP_DIR"

# Everybody's orders, addresses and password hashes: for this account's eyes only.
umask 077

connection="$(env_or_empty DB_CONNECTION)"
host="$(env_or_empty DB_HOST)"
port="$(env_or_empty DB_PORT)"
socket="$(env_or_empty DB_SOCKET)"
username="$(env_or_empty DB_USERNAME)"
database="$(env_or_empty DB_DATABASE)"
[[ -n "$database" ]] || stop "DB_DATABASE is missing from .env"

DUMP="$BACKUP_DIR/storesyria-${LABEL}-${STAMP}.sql"
UNFINISHED+=("$DUMP")

# The password goes into the dump command's OWN environment only: not a command line, where `ps` would show
# it, and not a variable that outlives the call.
case "$connection" in
  mysql|mariadb)
    where=(-h "${host:-127.0.0.1}" -P "${port:-3306}")
    [[ -z "$socket" ]] || where=(--socket="$socket")
    MYSQL_PWD="$(env_or_empty DB_PASSWORD)" mysqldump --single-transaction --quick --routines --triggers \
      "${where[@]}" -u "$username" "$database" > "$DUMP" || stop "mysqldump failed"
    # Its last line. A dump that was cut off has tables and rows too, so looking for those proves nothing.
    tail -n 5 "$DUMP" | grep -q -- '-- Dump completed' || stop "the dump is not complete"
    grep -q 'CREATE TABLE' "$DUMP" || stop "the dump has no tables"
    ;;
  pgsql)
    PGPASSWORD="$(env_or_empty DB_PASSWORD)" pg_dump -Fc \
      -h "${host:-127.0.0.1}" -p "${port:-5432}" -U "$username" -d "$database" > "$DUMP" || stop "pg_dump failed"
    pg_restore -l "$DUMP" > /dev/null || stop "pg_restore cannot read the dump"
    ;;
  *) stop "no backup method for DB_CONNECTION='$connection'" ;;
esac

if [[ "$FILES" != "0" ]]; then
  # `uploads` is where the shops' pictures are; `storage/app` holds identity papers, app projects and receipts.
  # Two folders can be moved out of it by .env, so ask.
  kept=(uploads storage/app)
  for key in KYC_DISK_ROOT APP_STUDIO_DISK_ROOT; do
    folder="$(env_or_empty "$key")"
    [[ -z "$folder" || ! -d "$folder" ]] || kept+=("$folder")
  done
  ARCHIVE="$BACKUP_DIR/storesyria-${LABEL}-${STAMP}-files.tar.gz"
  UNFINISHED+=("$ARCHIVE")
  # tar answers 1 when a file changed while it was read, which a live shop does; anything above is a failure.
  tar --warning=no-file-changed -czf "$ARCHIVE" "${kept[@]}" || [[ $? -eq 1 ]] || stop "the files were not archived"
  gzip -t "$ARCHIVE" || stop "the archive of the files cannot be read"
  printf '%s\n' "$ARCHIVE"
fi

if [[ "$LABEL" == nightly && "$KEEP_DAYS" -gt 0 ]]; then
  find "$BACKUP_DIR" -maxdepth 1 -type f -name 'storesyria-nightly-*' -mtime "+$KEEP_DAYS" -delete
fi

printf '%s\n' "$DUMP"
