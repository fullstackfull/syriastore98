#!/usr/bin/env bash
#
# STORE SYRIA -- LOOK AT A SERVER AND SAY WHAT IS NOT READY. IT CHANGES NOTHING.
#
#   ./deployment/check-server.sh          run it as the user that owns the application
#
# It reads .env and says whether a value is good, never what it is. The only address it opens is the site's own
# (APP_URL): it asks for files that must not be served. Exit 0: nothing is wrong; warnings do not count.
#
# ENVIRONMENT
#   APP_DIR     default: the repository this script lives in
#   BACKUP_DIR  default /var/backups/storesyria
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=deployment/lib.sh
source "$HERE/lib.sh"
cd "${APP_DIR:-$(dirname "$HERE")}" || exit 1
BACKUP_DIR="${BACKUP_DIR:-/var/backups/storesyria}"

WRONG=0
ok()    { printf '  ok     %s\n' "$*"; }
wrong() { printf '\033[1;31m  WRONG  %s\033[0m\n' "$*"; WRONG=$((WRONG + 1)); }
# is <key> <pattern> <what to say when it does not match>
is()    { [[ "$(env_or_empty "$1" 2>/dev/null)" =~ $2 ]] && ok "$1" || wrong "$1: $3"; }
wish()  { [[ "$(env_or_empty "$1" 2>/dev/null)" =~ $2 ]] && ok "$1" || warn "$1: $3"; }

log "PHP"
php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' && ok "version" || wrong "PHP 8.2 or newer is needed"
for extension in curl dom fileinfo gd iconv intl mbstring openssl pdo_mysql simplexml sodium tokenizer xmlreader xmlwriter zip; do
  php -r "exit(extension_loaded('$extension') ? 0 : 1);" || wrong "the PHP extension $extension is missing"
done

log "Settings (.env)"
if [[ ! -f .env ]]; then
  wrong "there is no .env"
else
  [[ "$(stat -c %a .env)" =~ 0$ ]] && ok "only its owner and group can read .env" || wrong "everybody on this server can read .env: chmod 640 .env"
  is APP_ENV '^production$' "must be production"
  is APP_DEBUG '^(false|0)$' "must be false. true shows the settings, passwords included, to a visitor who meets an error"
  is APP_KEY '^base64:.{44}$' "is not set (php artisan key:generate, on a NEW installation only)"
  is APP_URL '^https://[^/]+/?$' "must be the public https address"
  is DB_CONNECTION '^(mysql|mariadb)$' "must be mysql or mariadb"
  is CACHE_STORE '^(database|redis)$' "must be database or redis: the claims that stop a double payment live there"
  is SESSION_DRIVER '^(database|redis|file)$' "is not a store that keeps sessions"
  is SESSION_SECURE_COOKIE '^(true|1)$' "must be true, or the sign-in cookie also travels without https"
  is KYC_DOCUMENT_KEY '.{32,}' "is not set, so identity papers cannot be stored"
  wish LOG_LEVEL '^(info|notice|warning|error)$' "debug fills the disk; use warning"
  wish MAIL_MAILER '^(smtp|sendmail|ses|postmark|mailgun)$' "no e-mail leaves this server"
  wish APP_STUDIO_GENERATOR_COMMAND '.' "is not set: App Builder cannot build an app here"
fi

log "Database"
if status="$(php artisan migrate:status --no-ansi 2>/dev/null)"; then
  pending="$(grep -c 'Pending' <<<"$status" || true)"
  [[ "$pending" -eq 0 ]] && ok "every migration has run" || wrong "$pending migrations have not run"
else
  wrong "the application cannot read its database, or its tables were never made"
fi

log "Folders"
for folder in storage/app storage/logs storage/framework/{cache,sessions,views} bootstrap/cache uploads; do
  [[ -d "$folder" && -w "$folder" ]] && ok "$folder" || wrong "$folder is missing, or $(id -un) cannot write to it"
done
[[ -f storage/installed ]] && ok "storage/installed" || wrong "storage/installed is missing, so sign-in leads to the installer: touch storage/installed"
[[ -L public/storage ]] && ok "public/storage" || wrong "public/storage is not a link: php artisan storage:link"
[[ -n "$(find storage bootstrap/cache -user root -print -quit 2>/dev/null)" && $EUID -ne 0 ]] \
  && wrong "root owns files under storage or bootstrap/cache; the web server cannot replace them"

log "What the web server gives away"
site="$(env_or_empty APP_URL 2>/dev/null)"; site="${site%/}"
if [[ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$site/login")" != "200" ]]; then
  wrong "$site/login does not answer 200, so the next checks were not made"
else
  ok "$site/login"
  # The document root is this repository. Rules: docs/security/p1-sec-40-{apache,nginx}-deny.conf
  for path in .env .env.example .git/HEAD composer.json artisan CLAUDE.md docs/security/P01-SECURITY-WORK-QUEUE.md \
              deployment/deploy.sh mobile/README.md config/app.php database/seeders/DatabaseSeeder.php \
              tests/TestCase.php storage/logs/laravel.log vendor/autoload.php install update/overview; do
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$site/$path")"
    [[ "$code" == "403" || "$code" == "404" ]] && ok "/$path is refused" || wrong "/$path answers $code and must not: see SERVER-SETUP.md, step 5"
  done
fi

log "Work in the background"
crontab -l 2>/dev/null | grep -v '^ *#' | grep -q 'schedule:run' && ok "the scheduler" \
  || warn "$(id -un) has no schedule:run line in cron. Another user or a systemd timer may have it; without any, nothing timed happens"
ps -eo args | grep -q '[q]ueue:work' && ok "the queue worker" || warn "no queue:work is running: the lottery's e-mails wait"

log "Backups"
newest="$(find "$BACKUP_DIR" -maxdepth 1 -name 'storesyria-*.sql' -mtime -2 -print -quit 2>/dev/null)"
[[ -n "$newest" ]] && ok "there is one from the last two days" || wrong "no database backup from the last two days in $BACKUP_DIR"
free="$(df -Pk . | awk 'NR==2 { print int($4 / 1048576) }')"
[[ "$free" -ge 5 ]] && ok "free disk" || warn "less than 5 GB of disk is free"

printf '\n'
if [[ "$WRONG" -eq 0 ]]; then echo "Nothing is wrong."; else echo "$WRONG things are wrong."; exit 1; fi
