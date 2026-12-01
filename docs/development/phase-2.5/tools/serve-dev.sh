#!/bin/sh
#
# The merchant dev server the Phase 2.5 live harnesses expect on 127.0.0.1:8899.
# =================================================================================================
#
# Every `*-live.cjs`, `probe-*.cjs`, `render-matrix.cjs` and `find-offbrand-colours.cjs` in this
# directory assumes a server is already running there, signed-in-able as merchant@example.test.
# NOTHING IN THE REPOSITORY SAID HOW TO START IT, and that cost a round after a container restart:
# the server came up, bound the port, and answered 500 on every route.
#
# THE THREE VARIABLES ARE NOT OPTIONAL AND ONE OF THEM IS NOT OBVIOUS.
#
#   DB_DATABASE    .env sets DB_CONNECTION=sqlite and NO DB_DATABASE, so the default is
#                  database/database.sqlite, which does not exist. The fixture is p2dev.sqlite.
#
#   CACHE_STORE    .env says `database`. The harness tools write `cust_darklayout` through
#                  Eloquent and then read it back from the server; they pass CACHE_STORE=file, and
#                  a server on a different cache store serves the pre-write row. That is the
#                  defect recorded in PHASE-02 section 4 -- "my own dark-mode screenshots were not
#                  dark" -- and it reproduces the moment these disagree.
#
#   SESSION_DRIVER .env says `database`. THE p2dev FIXTURE HAS 133 TABLES AND `sessions` IS NOT
#                  ONE OF THEM, and no migration under database/migrations/ creates it. Without
#                  this line every route answers 500 with "no such table: sessions" -- including
#                  /login, so the failure looks like a broken application rather than a missing
#                  dev setting.
#
# DO NOT `export` THESE AND THEN RUN THE TEST SUITE IN THE SAME SHELL.
# IT DESTROYS THIS FIXTURE. Not "may" -- it did, on 2026-11-05 at 10:42, and again on 2026-11-06.
#
# THIS IS NO LONGER ONLY A WARNING. P2.5-SAFETY made the guard see it: tests/bootstrap.php now
# asserts EVERY source ($_ENV, $_SERVER, getenv()) instead of the first one that exists, so the
# suite aborts BEFORE ANY TEST LOADS and the fixture survives. Proved on a throwaway copy: the
# same command that emptied this file now prints "ABORTING TEST RUN BEFORE ANY TEST LOADED ...
# $_SERVER carries DB_DATABASE=..." and leaves users=5 products=32 orders=62 untouched.
# The warning stays because the guard is a floor, not a licence to export.
#
# phpunit.xml pins the suite to sqlite `:memory:` with CACHE_STORE=array. A real environment
# variable WINS over phpunit.xml, so an exported DB_DATABASE points the WHOLE SUITE at this file.
# The suite then does what a test suite does: it migrates a clean schema. `p2dev.sqlite` came out
# the other side with all 133 tables present and EVERY ROW GONE -- no merchant, no store, no
# orders -- and `set-admin-preview-state.php` answered `error: no user merchant@example.test` for
# every harness that depends on it.
#
# The visible symptom is milder than the real damage and that is the trap:
#
#     with the four variables exported   297 failed, 899 passed   <- looks like a code regression
#     same commit, same minute, without  1196 passed
#
# A reader sees 297 failures, re-runs without the leak, sees green, and concludes it was a fluke.
# The fixture is already gone by then, and it is GITIGNORED, so `git status` says nothing.
#
# RECOVERY, in this order:
#   1. `database/seed-p2dev.php` is the canonical creator (see phase-2/RESUME-POINT-2026-10-27.md).
#   2. Failing that, a copy: the one used on 2026-11-05 was an earlier snapshot of this file.
#   3. EITHER WAY, THEN:
#        rm -rf storage/framework/cache/data/*
#        docs/development/phase-2.5/tools/seed-dev-interaction-fixtures.php
#      The cache clear is NOT optional. 79 of the 95 models are `Cachable`, the file cache was
#      populated while the database was empty, and the seeder refused with "fixture is missing a
#      store or merchant@example.test" against a restored database that demonstrably had both.
#
#   4. AND THEN DELETE THE TWO PREVIEW SETTINGS ROWS. This step is new on 2026-11-06 and it cost
#      an hour, because every symptom points at the stylesheets rather than at ownership:
#
#        php -r '$d=new PDO("sqlite:database/p2dev.sqlite");
#                $d->exec("delete from settings where name in (\"cust_darklayout\",\"SITE_RTL\")");'
#        php artisan cache:clear        # with the three variables PREFIXED, never exported
#
#      WHY. `getAdminAllSetting()` (helper.php:740) filters on `created_by`, and `creatorId()`
#      returns a type-`admin` user's OWN id -- so the merchant fixture needs rows owned by HER
#      (id 2). After a rebuild the two rows come back owned by id 1, and
#      `App\Services\SettingOwnership::keep` -- P1-PLT-07, a deliberate security control -- makes
#      an UPDATE unable to change a row's owner: "An update may change the value; it may never
#      change who the row belongs to." So `set-admin-preview-state.php` reports success, the value
#      really is written, and every harness still reads the LIGHT theme and fails its own premise
#      with `data-ss-theme [null]`. Deleting the rows is the only route, because the tool's INSERT
#      path stamps the first `type = 'admin'` user and `keep` leaves a console insert alone.
#
#      MEASURED: before, `check-dark-form-surfaces-live.cjs` could not get past its premises;
#      after the delete and one run of the state tool, owner=2 and it reports 20 checks 0 failed.
#      Do NOT "fix" this by making the tool rewrite `created_by` -- that is the thing P1-PLT-07
#      exists to prevent, and it was tried first.
#
# Run the harness in its own shell, or prefix the variables onto the single command that needs
# them (`DB_DATABASE=... node render-matrix.cjs ...`) rather than exporting them.
#
# THE FIXTURE ALSO NEEDS PERMISSIONS, and a server alone is not enough.
#
# render-matrix.cjs signs in as merchant@example.test, and a screen that account cannot open
# answers with `redirect()->back()` -- so the harness records HTTP 200 and photographs the
# dashboard. P2.5-WEB-FINAL hit this on nine routes at once and produced eleven distinct images
# from seventeen, every row reporting "ok". Run this once per fresh container, BEFORE capturing:
#
#     docs/development/phase-2.5/tools/grant-dev-harness-permissions.sh
#
# It grants thirteen named permissions to the dev fixture only, each one its controller's own
# guard, plus the `taxes` setting TaxController wants on top of its permission. It weakens no gate.
#
# usage:  docs/development/phase-2.5/tools/serve-dev.sh   (leave it running; harnesses connect to it)
#
set -e
export DB_CONNECTION=sqlite
export DB_DATABASE="$(cd "$(dirname "$0")/../../../.." && pwd)/database/p2dev.sqlite"
export CACHE_STORE=file
export SESSION_DRIVER=file

# ---------------------------------------------------------------------------------------------
# APP_KEY AND APP_DEBUG ARE SET HERE, EXPLICITLY, BECAUSE THERE IS NO `.env` AND BOTH MATTER.
#
# `php artisan serve` with no `.env` answers HTTP 500 on EVERY route with
# "No application encryption key has been specified" -- and with APP_DEBUG off, which is what a
# measurement run needs, the 500 page says only "Server Error". Measured 2026-12-01: that reads
# exactly like a broken application. The key comes from the TRACKED `.env.testing`, whose APP_KEY
# is an all-zeros placeholder and not a secret; nothing new is written and no file is created.
#
# APP_DEBUG=false is asserted rather than assumed. `config/app.php` already defaults it to false,
# but the whole contrast instrument depends on it: with the bar on, a harness measures
# `span.phpdebugbar-badge` at 3.89:1 and the number of phantom findings is however many badges the
# bar happens to show. The harnesses count `.phpdebugbar` roots per cell as the second line of
# defence; this is the first, and the banner below prints the setting the run actually used.
# ---------------------------------------------------------------------------------------------
export APP_DEBUG=false
if [ -z "${APP_KEY:-}" ] && [ -f .env.testing ]; then
    export APP_KEY="$(sed -n 's/^APP_KEY=//p' .env.testing | head -1)"
fi

[ -f "$DB_DATABASE" ] || { echo "fixture missing: $DB_DATABASE" >&2; exit 1; }

cd "$(dirname "$0")/../../../.."

# ---------------------------------------------------------------------------------------------
# PHASE 03: /themes/... MUST RESOLVE, OR EVERY STOREFRONT CAPTURE IS OF AN UNSTYLED PAGE.
#
# `themes/` sits at the REPOSITORY ROOT, not under `public/`. On the live host that is fine and
# needs no rule: the document root IS the repository root (P1-SEC-40 measured this), and the
# front-controller rewrite is guarded by `RewriteCond %{REQUEST_FILENAME} !-f`, so Apache serves
# `<root>/themes/stylique/assets/css/all.min.css` directly. Note `themes` is deliberately NOT in
# .htaccess's `^(css|assets|...|vendor)/` alternation -- it does not need to be.
#
# `php artisan serve` serves `public/` ONLY, so in development every one of those files 404s.
# MEASURED on the storefront before this line existed: 23 images, 6 stylesheets and 4 scripts all
# present on disk, all 404 over HTTP, and the resulting capture showed a storefront with no theme
# CSS at all. A baseline taken that way is a photograph of a bug in the harness.
#
# The symlink makes development answer what production already answers. It is DEV-ONLY and
# gitignored: committing it would put a second, redundant path to the same files on the live host.
# ---------------------------------------------------------------------------------------------
# MEASURED, not guessed: of the ten directories .htaccess names in its rewrite alternation
# (`^(css|assets|market_assets|images|landing|uploads|storage|installer|js|vendor)/`), seven already
# live under public/ and resolve in development unchanged. Two do not:
#
#   themes/   265 files at the repository root -- every theme stylesheet, script and image
#   uploads/  908 files at the repository root -- every product, category and brand image
#
# Both are served by production directly, for the reason above. Both 404 under `artisan serve`,
# which is why a storefront capture taken without these links shows an unstyled page with broken
# product imagery and no indication that the cause is the harness rather than the product.
#
# `storage/` is DELIBERATELY NOT BRIDGED. `public/storage` is a TRACKED REGULAR FILE containing the
# vendor's absolute build path instead of a symlink -- a real, recorded defect that affects every
# deployment, not only this container. Linking around it here would hide the one thing a developer
# most needs to see. It stays broken in development because it is broken everywhere.
for _d in themes uploads; do
    if [ ! -e "public/$_d" ]; then
        ln -s "../$_d" "public/$_d" && echo "dev: linked public/$_d -> ../$_d (see the note above)"
    fi
done

# ---------------------------------------------------------------------------------------------
# THE PORT IS OVERRIDABLE, BECAUSE A PORT COLLISION MAKES YOU MEASURE ANOTHER LANE'S CODE.
#
# Recorded on this project: a lane measured port 8899 and got a DIFFERENT worktree's server, and
# with the wrong document root every stylesheet answered 200 as `text/html` and parsed to ZERO
# rules -- so a completely unstyled page reported "0 contrast failures". 8899 stays the default so
# every existing harness invocation keeps working; `PORT=8931 serve-dev.sh` is how a second
# worktree gets a server of its own. The banner prints the port AND the document root it is
# serving, because those are the two readings that tell you whose code you are about to measure.
# ---------------------------------------------------------------------------------------------
_port="${PORT:-8899}"
echo "dev: serving $(pwd)/public on 127.0.0.1:${_port}  (repo root: $(pwd))"
echo "dev: APP_DEBUG=${APP_DEBUG}  APP_KEY=$([ -n "${APP_KEY:-}" ] && echo present || echo MISSING)  DB=${DB_DATABASE}"

exec php artisan serve --host=127.0.0.1 --port="${_port}"
