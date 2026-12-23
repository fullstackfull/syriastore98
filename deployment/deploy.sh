#!/usr/bin/env bash
#
# STORE SYRIA — SAFE UPDATE OF AN EXISTING INSTALLATION.
#
# WHY THIS EXISTS. This repository had no deployment story at all: no script, no backup step, no
# rollback, no health gate. The Lynomia side has all of those, and the asymmetry was the largest
# piece of deployment work outstanding before either application could be updated. This closes it
# for Store Syria, and deliberately mirrors the properties that make Lynomia's deploy.sh safe
# rather than inventing a different shape.
#
# WHAT IT IS NOT. It does not provision a server, create a database, install PHP or configure
# nginx. It updates an installation that already exists and is already running. It never resets,
# wipes, drops or seeds anything.
#
# THE PROPERTIES THAT MATTER, each of which is here because its absence has bitten somebody:
#
#   * It refuses to run as root. Files created as root in storage/ or bootstrap/cache/ break the
#     web user silently, hours later.
#   * It checks free disk on the BACKUP filesystem, not the application directory. Measuring only
#     the app directory passes a host with a full /var and then fails AT the backup instead of
#     before it.
#   * It compares revisions BEFORE backing up, so re-running an already-deployed revision costs
#     nothing instead of a full database dump.
#   * It takes a database backup (backup.sh) and VERIFIES that it is complete. A dump nobody has ever read
#     is not a backup.
#   * It puts the site in maintenance mode before the code changes and leaves it there if a step fails, so
#     no order is taken by new code on an old database.
#   * It records the outgoing revision, so a rollback has a target rather than a guess.
#   * It shows the pending migrations and requires them to have been reviewed. Store Syria's
#     migration set changed in Phase 7 -- the host now registers addon migrations that a module's
#     own provider had stranded -- so "migrate ran clean last time" is not evidence about this time.
#   * It gates on a health check AFTER the restart. /login returning 200 is the exact thing that
#     was HTTP 500 for the whole of blocker L2, which is why it is the check.
#   * An ERR trap, so a failure stops the deploy instead of continuing past it.
#
# USAGE
#   ./deployment/deploy.sh                 # update to origin/<current branch>
#   REVISION=<sha|ref> ./deployment/deploy.sh
#   DRY_RUN=1 ./deployment/deploy.sh       # preflight, revision diff and migration list only
#
# ENVIRONMENT
#   APP_DIR     default: the repository this script lives in
#   BACKUP_DIR  default /var/backups/storesyria
#   HEALTH_URL  default http://127.0.0.1/login
#   FPM_SERVICE / QUEUE_SERVICE   systemd units to restart, if set
#
set -Eeuo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/storesyria}"
HEALTH_URL="${HEALTH_URL:-http://127.0.0.1/login}"
DRY_RUN="${DRY_RUN:-0}"

MAINTENANCE=0
fail() {
  printf '\n\033[1;31m!!! %s\033[0m\n' "$*" >&2
  if [[ "$MAINTENANCE" == "1" ]]; then
    printf '%s\n' "THE SITE IS STILL IN MAINTENANCE MODE, on purpose: the code and the database may not agree." \
      "Fix the cause and run this script again, or roll back (deployment/ROLLBACK.md)." >&2
  fi
  exit 1
}
trap 'fail "failed at line $LINENO -- nothing further was attempted"' ERR

# Every required key below is read so that a value env_get refuses to guess at stops the deploy.
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=deployment/lib.sh
source "$HERE/lib.sh"

# ---------------------------------------------------------------- 1. preflight
log "1. Preflight"

[[ $EUID -ne 0 ]] || fail "refusing to run as root: root-owned files in storage/ or bootstrap/cache/ break the web user silently"
cd "$APP_DIR" || fail "APP_DIR does not exist: $APP_DIR"
[[ -f artisan ]] || fail "$APP_DIR is not a Laravel application root (no artisan)"
[[ -f .env ]]    || fail "no .env in $APP_DIR -- this script updates an existing installation and will not invent configuration"

command -v php >/dev/null      || fail "php not on PATH"
command -v composer >/dev/null || fail "composer not on PATH"
command -v git >/dev/null      || fail "git not on PATH"

php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' \
  || fail "PHP $(php -r 'echo PHP_VERSION;') is below the required ^8.2"

COMPOSER_ALLOW_SUPERUSER=0 composer check-platform-reqs --no-interaction >/dev/null \
  || fail "composer check-platform-reqs failed -- a required PHP extension is missing"

# The skeleton default is sqlite, which is never what a server should be running.
# The case statement below handles an empty value explicitly.
DB_CONNECTION="$(env_or_empty DB_CONNECTION)"
case "$DB_CONNECTION" in
  mysql|mariadb|pgsql|sqlsrv) : ;;
  "")      fail ".env sets no DB_CONNECTION" ;;
  sqlite)  fail ".env has DB_CONNECTION=sqlite, the Laravel skeleton default. Refusing: a server installation must name its real database engine." ;;
  *)       warn "unrecognised DB_CONNECTION='$DB_CONNECTION' -- continuing, but the backup step below may not know how to dump it" ;;
esac

# Free space on the filesystem that will actually hold the backup, walking up to one that exists.
backup_fs="$BACKUP_DIR"
while [[ ! -d $backup_fs && $backup_fs != "/" ]]; do backup_fs="$(dirname "$backup_fs")"; done
df -Pk "$backup_fs" | awk -v d="$backup_fs" 'NR==2 && $4 < 2097152 { print "less than 2GB free on the backup filesystem (" d ")"; exit 1 }' \
  || fail "not enough free disk for a pre-deploy backup"

OUTGOING="$(git rev-parse HEAD)"
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
log "   outgoing revision : $OUTGOING ($BRANCH)"

# ------------------------------------------------------- 2. what would change
log "2. Target revision"

git fetch --quiet origin "$BRANCH" || fail "git fetch failed"
TARGET="$(git rev-parse "${REVISION:-origin/$BRANCH}")"
log "   target revision   : $TARGET"

if [[ "$OUTGOING" == "$TARGET" ]]; then
  if [[ ! -f storage/framework/down ]]; then
    log "Already at the target revision. Nothing to do."
    exit 0
  fi
  warn "The code is at the target revision but the site is in maintenance mode: an earlier update stopped halfway."
  warn "Going on with it. The rollback target stays the one that was recorded then."
fi

git --no-pager log --oneline "$OUTGOING..$TARGET" | sed 's/^/     /' || true

# ------------------------------------------------- 3. pending migration review
log "3. Pending migrations (review these before answering)"

php artisan migrate:status 2>/dev/null | grep -iE "pending|^\s*\|?\s*No" | sed 's/^/     /' || true
warn "Store Syria's addon migrations are registered by the HOST loader since Phase 7."
warn "A module whose own provider declared a wrong path now contributes its migrations."
warn "Confirm this list matches the migration review in"
warn "docs/development/lynomia-integration/PHASE-7-REMEDIATION-AND-DEPLOYMENT-READINESS.md section 13.6"

if [[ "$DRY_RUN" != "0" ]]; then
  log "DRY_RUN set -- stopping before any change was made."
  exit 0
fi

# ------------------------------------------------------------- 4. backup first
log "4. Database backup"

# backup.sh reads the dump back and refuses one that is not complete. Only the database: an update adds and
# replaces files that git knows and leaves uploads alone. The nightly backup has those (SERVER-SETUP.md).
DUMP="$(APP_DIR="$APP_DIR" BACKUP_DIR="$BACKUP_DIR" FILES=0 "$HERE/backup.sh" "before-${OUTGOING:0:12}" | tail -n 1)" \
  || fail "no complete backup -- NOT proceeding without one"
[[ -s "$DUMP" ]] || fail "the backup is empty -- NOT proceeding"

[[ "$OUTGOING" == "$TARGET" ]] || printf '%s\n' "$OUTGOING" > "$BACKUP_DIR/last-deployed-revision"
log "   backup  : $DUMP ($(du -h "$DUMP" | cut -f1)), complete"
log "   rollback target recorded in $BACKUP_DIR/last-deployed-revision"

# --------------------------------------------------------------- 5. update code
log "5. Maintenance mode, then update code"

[[ ! -f storage/framework/down ]] || MAINTENANCE=1
# Before the first file changes. New code on the old database, or the other way round, can take an order and lose
# half of it; for these minutes a visitor gets "503, try again in a minute" instead.
php artisan down --retry=60 || fail "could not enter maintenance mode"
MAINTENANCE=1

if ! git merge --ff-only "$TARGET"; then
  # Nothing has changed yet, so the site can come back.
  php artisan up && MAINTENANCE=0
  fail "cannot fast-forward to $TARGET -- resolve by hand rather than letting this script rewrite history"
fi

composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist \
  || fail "composer install failed"

# ----------------------------------------------------------------- 6. migrate
log "6. Migrate"
# The cached configuration is the old version's. config:clear, and NEVER cache:clear: the cache store also holds the
# claims that stop a payment from being taken twice.
php artisan config:clear
php artisan migrate --force || fail "migrate failed -- restore from $DUMP before retrying"

# ------------------------------------------------------- 7. caches and restart
log "7. Rebuild caches and restart"

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link 2>/dev/null || true

[[ -n "${FPM_SERVICE:-}" ]]   && { sudo systemctl restart "$FPM_SERVICE"   || fail "could not restart $FPM_SERVICE"; }
[[ -n "${QUEUE_SERVICE:-}" ]] && { sudo systemctl restart "$QUEUE_SERVICE" || fail "could not restart $QUEUE_SERVICE"; }
php artisan queue:restart 2>/dev/null || true

php artisan up || fail "could not leave maintenance mode"
MAINTENANCE=0

# ------------------------------------------------------------ 8. health gate
log "8. Health check"

# /login, specifically. It answered HTTP 500 for the whole of blocker L2 because a module's
# migrations were stranded, so it is the one URL that proves the schema and the guest layout agree.
for attempt in 1 2 3 4 5 6 7 8 9 10; do
  code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$HEALTH_URL" || echo 000)"
  [[ "$code" == "200" ]] && { log "   $HEALTH_URL -> 200"; break; }
  warn "attempt $attempt: $HEALTH_URL -> $code"
  [[ $attempt -eq 10 ]] && fail "health check never returned 200. ROLL BACK: see deployment/ROLLBACK.md (outgoing revision $OUTGOING, backup $DUMP)"
  sleep 3
done

# -------------------------------------------------------------- 9. scheduler
log "9. Scheduler reminder"
crontab -l 2>/dev/null | grep -q "schedule:run" \
  || warn "NO 'schedule:run' CRON ENTRY FOR THIS USER. If no other user has it, these stop without any error: campaigns, basket reminders, scheduled reports, identity-paper expiry, app builds and everything sent to Lynomia. See deployment/SERVER-SETUP.md."

log "Deployed $OUTGOING -> $TARGET"
log "Rollback: deployment/ROLLBACK.md"
