#!/usr/bin/env bash
# =====================================================================================
# J32 — EXECUTE THE ARMED DOCUMENT-ROOT DENY RULES AGAINST REAL APACHE AND REAL NGINX.
#
# WHY THIS IS A SCRIPT AND NOT A TEST. The suite has no web server in its process, so
# every assertion it can make about these directives is a MODEL of how Apache and
# nginx read them (`Tests\Support\Security\EvaluatesServerDirectives`). This script is
# the measurement. This project's rule is that evidence which cannot live in the suite
# goes in `tests/Support/Security/bin/` as an executable script stating its own
# preconditions, because a conditionally-skipped test would break the declared
# outcome set.
#
# PRECONDITIONS, all of them checked below rather than assumed:
#   - `apache2` and `nginx` binaries on PATH (Debian/Ubuntu layout for the module
#     directory, /usr/lib/apache2/modules)
#   - `curl`
#   - two free TCP ports (18080 Apache, 18081 nginx; override with APACHE_PORT /
#     NGINX_PORT)
#   - permission to bind them and to write a temporary directory
#
# WHAT IT DOES NOT DO. It touches no live host, reads no production configuration and
# changes nothing outside its own temporary directory, which it removes on exit. It
# proves what the committed directives do when a server really reads them; it proves
# nothing about any deployment, and none is authorised.
#
# THE THROWAWAY DOCUMENT ROOT MIMICS THE REAL LAYOUT, which is the only way the
# NEGATIVE controls mean anything: uploads reach the browser as /storage/uploads/<f>,
# rewritten to public/storage/<...> and resolved through the public/storage symlink to
# storage/app/public. A deny on /storage/ wholesale would break every product image,
# so the upload is served through that whole chain here rather than placed where the
# deny obviously misses it.
#
# Usage: tests/Support/Security/bin/verify-document-root-deny-rules.sh
# Exit code 0 = every check passed. Non-zero = the number of failed checks.
# =====================================================================================
set -u

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
APACHE_PORT="${APACHE_PORT:-18080}"
NGINX_PORT="${NGINX_PORT:-18081}"
APACHE_MODULES="${APACHE_MODULES:-/usr/lib/apache2/modules}"

PASSED=0
FAILED=0
SKIPPED_SERVERS=()

say() { printf '%s\n' "$*"; }
hr()  { printf '%s\n' '-------------------------------------------------------------------------------'; }

require() {
  local what="$1"
  if ! command -v "$what" >/dev/null 2>&1; then
    say "PRECONDITION NOT MET: '$what' is not on PATH."
    return 1
  fi
  return 0
}

require curl || exit 70

WORK="$(mktemp -d)"
DOCROOT="$WORK/docroot"
if [ "${KEEP_WORKDIR:-0}" = "1" ]; then
  trap 'pkill -f "$WORK" >/dev/null 2>&1; sleep 0.2; say "work dir kept: $WORK"' EXIT
else
  trap 'pkill -f "$WORK" >/dev/null 2>&1; sleep 0.2; rm -rf "$WORK"' EXIT
fi

# --- the throwaway document root -----------------------------------------------------
KYC_NAME="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"

mkdir -p "$DOCROOT"/{public/js,public/css,storage/app/public/uploads/logo,storage/logs,storage/framework/sessions,.git/objects/info,database/migrations,tests}
mkdir -p "$DOCROOT/storage/app/private/kyc/7/store_syria"

cp "$REPO_ROOT/.htaccess" "$DOCROOT/.htaccess"
cp "$REPO_ROOT/public/.htaccess" "$DOCROOT/public/.htaccess"

# A front controller that does not need PHP to prove it was REACHED: without a PHP
# handler Apache and nginx both hand back its bytes with 200, which is the fact under
# test (the request was routed here rather than refused).
printf 'FRONT-CONTROLLER-REACHED\n' > "$DOCROOT/index.php"
printf 'FRONT-CONTROLLER-REACHED\n' > "$DOCROOT/public/index.php"

printf 'console.log(1)\n'            > "$DOCROOT/public/js/flipdown.js"
printf ':root{--x:1}\n'              > "$DOCROOT/public/css/store-syria-ds.css"
printf 'JPEGBYTES\n'                 > "$DOCROOT/storage/app/public/uploads/logo/brand.jpg"
ln -s ../storage/app/public           "$DOCROOT/public/storage"

# The identity document, in the real shape: <store>/<authority>/<64 hex>, no extension.
printf 'PASSPORT-SCAN-BYTES\n'       > "$DOCROOT/storage/app/private/kyc/7/store_syria/$KYC_NAME"

printf 'log line\n'                  > "$DOCROOT/storage/logs/laravel.log"
printf 'session\n'                    > "$DOCROOT/storage/framework/sessions/abcdef"
printf 'ref: refs/heads/main\n'      > "$DOCROOT/.git/HEAD"
printf '[core]\n'                    > "$DOCROOT/.git/config"
printf 'P pack-abc.pack\n'           > "$DOCROOT/.git/objects/info/packs"
printf '{}\n'                        > "$DOCROOT/composer.lock"
printf 'DROP TABLE x;\n'             > "$DOCROOT/dump.sql"
printf 'DROP TABLE x;\n'             > "$DOCROOT/backup.sql.gz"
printf 'APP_KEY=not-a-real-key\n'    > "$DOCROOT/.env"
printf 'vendor\n'                    > "$DOCROOT/.gitignore"
printf 'root = true\n'                > "$DOCROOT/.editorconfig"
printf '* text=auto\n'               > "$DOCROOT/.gitattributes"
printf '<?php\n'                     > "$DOCROOT/database/migrations/2026_01_01_000000_x.php"
printf '<?php\n'                     > "$DOCROOT/tests/SomeTest.php"

# 2026-12-22: the rest of the repository, which the document root also holds.
mkdir -p "$DOCROOT"/{docs/security,.github/workflows,app/Models,themes/stylique/assets,uploads/2,public/vendor/datatables,vendor/composer,.well-known/acme-challenge,packages/workdo/SkipCart/src/resources/assets}
printf 'internal\n' | tee "$DOCROOT/docs/security/note.md" "$DOCROOT/CLAUDE.md" "$DOCROOT/.github/workflows/ci.yml" \
  "$DOCROOT/.env.production" "$DOCROOT/app/Models/User.php" "$DOCROOT/themes/stylique/verification.php" \
  "$DOCROOT/uploads/2/avatar.php" "$DOCROOT/vendor/composer/installed.json" > /dev/null
printf 'asset\n' | tee "$DOCROOT/themes/stylique/assets/a.js" "$DOCROOT/uploads/2/photo.jpg" "$DOCROOT/public/vendor/datatables/d.js" \
  "$DOCROOT/.well-known/acme-challenge/token" "$DOCROOT/packages/workdo/SkipCart/src/resources/assets/a.css" > /dev/null

chmod -R a+rX "$WORK"

# --- the expectations ----------------------------------------------------------------
# Each row: <expectation> <url-path> <description>
#   deny  -> the server must NOT hand back the body (404 or 403)
#   serve -> the server must hand it back (200)
EXPECTATIONS=(
  "deny|/storage/app/private/kyc/7/store_syria/$KYC_NAME|an identity document by its exact path"
  "deny|/storage/app/private/kyc/|the identity-document directory"
  "deny|/storage/logs/laravel.log|the application log"
  "deny|/storage/framework/sessions/abcdef|the framework cache"
  "deny|/.git/HEAD|version-control metadata"
  "deny|/.git/config|version-control configuration"
  "deny|/.git/objects/info/packs|the packfile index"
  "deny|/.env|the dotenv file"
  "deny|/composer.lock|a dependency manifest"
  "deny|/.gitignore|a git dotfile that is not the .git directory"
  "deny|/.editorconfig|an editor config file"
  "deny|/.gitattributes|a git attributes file"
  "deny|/dump.sql|a database dump by extension"
  "deny|/backup.sql.gz|a compressed dump"
  "deny|/database/migrations/2026_01_01_000000_x.php|an internal directory"
  "deny|/tests/SomeTest.php|the test suite"
  "deny|/docs/security/note.md|an internal document"
  "deny|/CLAUDE.md|the instructions"
  "deny|/.github/workflows/ci.yml|a workflow"
  "deny|/.env.production|another dotenv file"
  "deny|/app/Models/User.php|application code"
  "deny|/themes/stylique/verification.php|a PHP file among theme assets"
  "deny|/uploads/2/avatar.php|A PHP FILE AMONG THE UPLOADS"
  "deny|/vendor/composer/installed.json|the list of dependencies"
  "serve|/themes/stylique/assets/a.js|a theme script"
  "serve|/uploads/2/photo.jpg|an uploaded photo"
  "serve|/vendor/datatables/d.js|a library asset, through the rewrite beside the real vendor folder"
  "serve|/packages/workdo/SkipCart/src/resources/assets/a.css|a module stylesheet"
  "serve|/.well-known/acme-challenge/token|a certificate challenge"
  "serve|/index.php|the front controller by name"
  "serve|/storage/uploads/logo/brand.jpg|AN UPLOADED IMAGE, through the rewrite and the symlink"
  "serve|/public/css/store-syria-ds.css|a stylesheet by its public-prefixed URL"
  "serve|/public/js/flipdown.js|a script by its public-prefixed URL"
  "serve|/verification/documents/7/download|THE MERCHANT'S AUTHORISED DOCUMENT DOOR, routed to the front controller"
  "serve|/verification|the merchant's verification screen"
  "serve|/platform/verification|the operator's review queue"
  "serve|/|the site root"
  # A MEASURED DIVERGENCE BETWEEN THE TWO SUPPORTED SERVERS, pinned in both directions
  # rather than smoothed over, because reading either directive alone predicts the
  # other server's answer and gets it wrong.
  #
  #   Apache  the dump deny is a <FilesMatch>, which tests the FINAL filename of the
  #           request -- and for a route-shaped URL the rewrite has already made that
  #           `index.php`. So the route is SERVED.
  #   nginx   `location ~* \.(sql|...)$` tests the URI, and a regex location beats the
  #           `location /` catch-all, so the same URL is REFUSED before try_files.
  #
  # nginx is the stricter of the two and fails CLOSED, so neither rule is weakened to
  # match the other. The shape is not reachable through the product in any case: a slug
  # comes from `Str::slug()`, which strips the dot such a URL needs. If that ever
  # changes, these rows say which server notices.
  "serve@apache|/shop/my-store/product/vintage-radio.old|a route ending in a denied extension (Apache serves it)"
  "serve@apache|/shop/my-store/product/travel.log|the same, with .log"
  "serve@apache|/shop/my-store/product/notebook.db|the same, with .db"
  "deny@nginx|/shop/my-store/product/vintage-radio.old|a route ending in a denied extension (nginx refuses it -- stricter, fails closed)"
  "deny@nginx|/shop/my-store/product/travel.log|the same, with .log"
  "deny@nginx|/shop/my-store/product/notebook.db|the same, with .db"
)

probe() {
  local base="$1" path="$2"
  curl -s -o /dev/null -w '%{http_code}' --max-time 5 "${base}${path}" 2>/dev/null
}

run_matrix() {
  local server="$1" base="$2" key="$3"

  hr
  say "$server  ($base)"
  hr

  local row expectation path description code verdict only
  for row in "${EXPECTATIONS[@]}"; do
    IFS='|' read -r expectation path description <<< "$row"

    # `deny@nginx` / `serve@apache` -- a row that applies to one server only, used for
    # the measured divergence documented in EXPECTATIONS.
    only=""
    case "$expectation" in
      *@*) only="${expectation#*@}"; expectation="${expectation%@*}" ;;
    esac
    if [ -n "$only" ] && [ "$only" != "$key" ]; then
      continue
    fi

    code="$(probe "$base" "$path")"

    if [ "$expectation" = "deny" ]; then
      if [ "$code" = "404" ] || [ "$code" = "403" ]; then verdict=PASS; else verdict=FAIL; fi
    else
      if [ "$code" = "200" ]; then verdict=PASS; else verdict=FAIL; fi
    fi

    if [ "$verdict" = PASS ]; then PASSED=$((PASSED+1)); else FAILED=$((FAILED+1)); fi
    printf '  %-4s  %-5s  HTTP %-3s  %s\n' "$verdict" "$expectation" "$code" "$description"
  done

  # The one that matters most, measured on the BODY and not the status: the document's
  # bytes must not appear in any response at all.
  local body
  body="$(curl -s --max-time 5 "${base}/storage/app/private/kyc/7/store_syria/$KYC_NAME" 2>/dev/null)"
  if printf '%s' "$body" | grep -q 'PASSPORT-SCAN-BYTES'; then
    FAILED=$((FAILED+1))
    printf '  %-4s  %-5s  %-8s  %s\n' FAIL deny '-' 'THE DOCUMENT BYTES WERE RETURNED'
  else
    PASSED=$((PASSED+1))
    printf '  %-4s  %-5s  %-8s  %s\n' PASS deny '-' 'the document bytes are not in the response body'
  fi
}

# --- Apache --------------------------------------------------------------------------
if command -v apache2 >/dev/null 2>&1 && [ -d "$APACHE_MODULES" ]; then
  cat > "$WORK/apache.conf" <<CONF
ServerName 127.0.0.1
ServerRoot "$WORK"
PidFile "$WORK/apache.pid"
ErrorLog "$WORK/apache-error.log"
LogLevel warn
Listen 127.0.0.1:$APACHE_PORT

# mod_unixd and mod_log_config are COMPILED IN on Debian/Ubuntu -- apache2 -l lists
# them -- so loading them is a fatal "built-in and can't be loaded" error, not a no-op.
# (And nothing in this heredoc may use backticks: it is unquoted, so they would run.)
LoadModule mpm_prefork_module $APACHE_MODULES/mod_mpm_prefork.so
LoadModule authz_core_module $APACHE_MODULES/mod_authz_core.so
LoadModule authz_host_module $APACHE_MODULES/mod_authz_host.so
# mod_access_compat is required by the PRE-EXISTING <Files .env> block, which uses the
# 2.2 "Order Allow,Deny / Deny from all" spelling UNGUARDED. Without this module the
# whole .htaccess is a parse error and every request answers 500 -- measured here. It is
# enabled by default on Debian/Ubuntu, which is why the deployed host does not see that;
# the ARMED block below uses the <IfModule mod_authz_core.c> form and does not need it.
LoadModule access_compat_module $APACHE_MODULES/mod_access_compat.so
LoadModule mime_module $APACHE_MODULES/mod_mime.so
LoadModule dir_module $APACHE_MODULES/mod_dir.so
LoadModule alias_module $APACHE_MODULES/mod_alias.so
LoadModule rewrite_module $APACHE_MODULES/mod_rewrite.so
LoadModule env_module $APACHE_MODULES/mod_env.so

User www-data
Group www-data
TypesConfig /etc/mime.types
DirectoryIndex index.php index.html

DocumentRoot "$DOCROOT"

<Directory "$DOCROOT">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
CONF

  if apache2 -f "$WORK/apache.conf" -k start 2>"$WORK/apache-start.log"; then
    sleep 1
    run_matrix "APACHE $(apache2 -v | head -1 | sed 's/.*: //')" "http://127.0.0.1:$APACHE_PORT" apache
    apache2 -f "$WORK/apache.conf" -k stop >/dev/null 2>&1
  else
    SKIPPED_SERVERS+=("Apache: would not start — $(tr '\n' ' ' < "$WORK/apache-start.log")")
  fi
else
  SKIPPED_SERVERS+=("Apache: binary or module directory ($APACHE_MODULES) not present")
fi

# --- nginx ---------------------------------------------------------------------------
# `.htaccess` IS IGNORED ENTIRELY BY NGINX, which is the whole reason the sibling
# snippet exists: on this server every protection in the armed .htaccess disappears
# unless the snippet carries it. So the snippet is pasted in verbatim, exactly as its
# own header instructs, and the same matrix is driven against it.
if command -v nginx >/dev/null 2>&1; then
  mkdir -p "$WORK/nginx/logs" "$WORK/nginx/tmp"

  {
    cat <<CONF
worker_processes 1;
pid $WORK/nginx/nginx.pid;
error_log $WORK/nginx/logs/error.log warn;
daemon on;

events { worker_connections 64; }

http {
    include /etc/nginx/mime.types;
    default_type application/octet-stream;
    access_log off;
    client_body_temp_path $WORK/nginx/tmp;
    proxy_temp_path $WORK/nginx/tmp-proxy;
    fastcgi_temp_path $WORK/nginx/tmp-fcgi;
    uwsgi_temp_path $WORK/nginx/tmp-uwsgi;
    scgi_temp_path $WORK/nginx/tmp-scgi;

    server {
        listen 127.0.0.1:$NGINX_PORT;
        server_name 127.0.0.1;
        root $DOCROOT;
        index index.php index.html;
        disable_symlinks off;

CONF
    sed 's/^/        /' "$REPO_ROOT/docs/security/p1-sec-40-nginx-deny.conf"
    cat <<'CONF'

        # The stock Laravel catch-all, plus the host's own public/ mapping for the
        # asset URLs the application mints (`asset('public/...')` and /storage/...).
        location / {
            try_files $uri $uri/ @public;
        }

        location @public {
            rewrite ^/(css|assets|market_assets|images|landing|uploads|storage|installer|js|vendor)/(.*)$ /public/$1/$2 last;
            try_files /index.php =404;
        }
    }
}
CONF
  } > "$WORK/nginx.conf"

  if nginx -c "$WORK/nginx.conf" -p "$WORK/nginx" 2>"$WORK/nginx-start.log"; then
    sleep 1
    run_matrix "NGINX $(nginx -v 2>&1 | sed 's#.*/##')" "http://127.0.0.1:$NGINX_PORT" nginx
    nginx -c "$WORK/nginx.conf" -p "$WORK/nginx" -s quit >/dev/null 2>&1
  else
    SKIPPED_SERVERS+=("nginx: would not start — $(tr '\n' ' ' < "$WORK/nginx-start.log")")
  fi
else
  SKIPPED_SERVERS+=("nginx: binary not on PATH")
fi

hr
say "checks passed: $PASSED    checks failed: $FAILED"

if [ "${#SKIPPED_SERVERS[@]}" -gt 0 ]; then
  say ''
  say 'SERVERS NOT MEASURED (an accurate limitation, not a pass):'
  for s in "${SKIPPED_SERVERS[@]}"; do say "  - $s"; done
fi
hr

if [ "$FAILED" -gt 0 ]; then exit "$FAILED"; fi
if [ "${#SKIPPED_SERVERS[@]}" -gt 0 ]; then exit 70; fi
exit 0
