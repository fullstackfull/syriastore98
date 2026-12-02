# The Phase 03 fixture's STORE SET is now reproducible — measured, both arms

**Date:** 2026-12-01 · **Branch:** `claude/wip2-store` · **2 clean-database builds, 1 new ratchet**

Every dated Phase 03 capture names its store by slug. `storefront-matrix.cjs` declares five:
`damascus-textiles`, `aleppo-soap`, `p3fixt-no-theme`, `p3fixt-homs-tech`, `p3fixt-latakia-green`.
**The documented rebuild recipe produced three of them, and all three commands exited 0.**

That is not a fixture inconvenience. It is the state the whole Phase 03 evidence base was in: the
M0, M1 and M2 baselines and the `P03-A-03` axe sweep were taken against `damascus-textiles` and
`aleppo-soap`, and nobody could rebuild a database containing either. `PHASE-03-PERFORMANCE-TARGETS.md`
had already recorded one consequence — T7's residual 8 nodes were **not re-measurable here** — and
attributed it to the fixture rather than to a missing environment variable, because the cause was
invisible.

---

## 1. THE CAUSE — four links, each measured, and three of them exit 0

| | what was measured |
|---|---|
| 1 | **There is no `.env` in this repository.** `ls .env*` returns `.env.example` and `.env.testing` only, so `env('APP_ENV')` is unset and `config/app.php` falls back to **`production`**. |
| 2 | `database/seed-p2dev.php:15` is `if (! app()->environment(['local','testing'])) throw` — a correct, deliberate control on a script that mints a known super-admin password. **It threw.** And it is the **only** creator of `damascus-textiles` and `aleppo-soap`. |
| 3 | **`php artisan tinker --execute` prints the exception and EXITS 0.** Measured twice (`1-ARM-A…txt`). So the step is invisible to a reader, to `set -e`, and to CI. |
| 4 | `seed-storefront-fixture.php` then printed `no store with slug damascus-textiles, skipped` — once per absent store, **in three separate loops** — and **exited 0 as well**, because an absent store was treated as tolerable input rather than a broken premise. |

Link 2 is not a defect and is not touched. Links 3 and 4 are why nobody noticed links 1 and 2.

## 2. ARM A — the recipe exactly as the READMEs printed it

`1-ARM-A-recipe-without-app-env.txt`, on a clean `p2dev.sqlite`:

```
php artisan migrate:fresh --seed --force                                  exit 0
php artisan tinker --execute="require …/seed-p2dev.php"                   exit 0  + RuntimeException
php docs/development/phase-3/tools/seed-storefront-fixture.php            exit 1  ← NEW
```

**Before this change the third command exited 0** and printed a fixture summary for five stores,
two of which were the vendor's `my-store` and `stylique`. It now exits 1, lists each absent
declared store with the tool that creates it and what a capture needs it for, and names the cause
and the remedy verbatim:

```
FIXTURE INCOMPLETE:
  - declared store 'damascus-textiles' does not exist -- database/seed-p2dev.php is its creator, …
  - declared store 'aleppo-soap' does not exist -- database/seed-p2dev.php is its creator, …
  - ALL of the above are created by database/seed-p2dev.php, which REFUSES to run unless APP_ENV
    is local or testing (seed-p2dev.php:15) -- and there is no .env here, so the default is
    production. `php artisan tinker --execute` prints that exception and EXITS 0, so the step
    looked like it worked. Re-run it as:
      APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
```

## 3. ARM B — the documented sequence, and the store set it produces

`2-ARM-B-documented-sequence.txt`. `APP_DEBUG=false`, `CACHE_STORE=file`, `SESSION_DRIVER=file`,
`APP_ENV=local`, `DB_DATABASE=$PWD/database/p2dev.sqlite`, `APP_KEY` from the tracked `.env.testing`
placeholder. The full sequence now lives in the fixture tool's own usage block:

```
cd <repo>
export APP_KEY="$(sed -n 's/^APP_KEY=//p' .env.testing | head -1)"
export DB_CONNECTION=sqlite CACHE_STORE=file SESSION_DRIVER=file APP_DEBUG=false
export DB_DATABASE="$PWD/database/p2dev.sqlite"
: > "$DB_DATABASE"

APP_ENV=local php artisan cache:clear
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php
```

`cache:clear` is in the sequence rather than beside it: most models are `Cachable` and the file
cache is populated against the OLD database, which is the failure
`docs/development/phase-2.5/tools/serve-dev.sh` records as costing an hour.

**The measured set** (`3-store-set-after-arm-B.txt`), tool exit **0**, and the tool's own
per-store confirmation lines:

```
id   slug                     theme_id     prod   cust   active
1    my-store                 'stylique'   0      1      1     ← vendor seeder, NOT declared
2    stylique                 'stylique'   0      1      1     ← vendor seeder, NOT declared
3    damascus-textiles        'stylique'   32     3      1     ← declared
4    aleppo-soap              'stylique'   8      1      1     ← declared
5    p3fixt-no-theme          ''           0      1      1     ← declared
6    p3fixt-homs-tech         'techzonix'  8      1      1     ← declared
7    p3fixt-latakia-green     'greentic'   8      1      1     ← declared

declared store OK   damascus-textiles      id=3   (database/seed-p2dev.php)
declared store OK   aleppo-soap            id=4   (database/seed-p2dev.php)
declared store OK   p3fixt-no-theme        id=5   (this tool)
declared store OK   p3fixt-homs-tech       id=6   (this tool)
declared store OK   p3fixt-latakia-green   id=7   (this tool)
```

**The ids are 3–7, not 1–5, and that is why the media keying had to be fixed first.** The committed
fixture media tree is keyed by **slug** and staged at `uploads/<resolved id>/`, so an id the vendor
seeder shifts no longer breaks the staging: `0 copied, 44 already current` on this run, `39 copied,
5 already current` on the throwaway build an hour earlier. Any document that calls
`damascus-textiles` "store 1" means *first declared*, not id 1.

**`my-store` and `stylique` are deliberately NOT declared.** They are `PermissionTableSeeder`
artefacts of a stock install, no Phase 03 evidence names them, and declaring them would couple this
fixture to the vendor's seeder. The fixture tool still gives them a shopper, because every store in
the database gets one.

## 4. Pinned so it cannot come back

| | |
|---|---|
| `tests/Unit/Ui/StorefrontFixtureStoreSetIsReproducibleTest.php` | 4 tests, 16 assertions. (1) the tool declares the set once, as data; (2) an absent declared store reaches `$problems` and therefore `exit(1)`, and the refusal names `APP_ENV=local`; (3) `storefront-matrix.cjs`'s `FIXTURE_CUSTOMER` and `DECLARED_STORES` are the **same set in both directions**; (4) **no file under `docs/development/phase-3/` may print the `seed-p2dev.php` invocation without `APP_ENV=local`**. Red on all four before the change; assertion (2) re-reddened by reverting the one `$problems[]` line. |
| `DECLARED_STORES` in `seed-storefront-fixture.php` | the five slugs, each with the tool that creates it and what a capture needs it for. Two of the five are **not** this tool's own creations, which is exactly why completeness could not be derived from what it creates. |

**Ratchet (4) has no exemption, including for this lane's own prose.** The tool's docblock quotes the
broken recipe with a `<that>/seed-p2dev.php` placeholder rather than the literal, because an
exemption is where the next broken recipe would hide.

## 5. What this does NOT close

- **Five files outside Phase 03 print the same silently-failing chain** — measured 2026-12-01:
  `docs/development/phase-2/PHASE-02-HANDOFF.md:1024` and four phase-6 evidence READMEs
  (`adm-002-store-360-contrast-2026-12-01`, `gap-179-superadmin-ux-slice-3`,
  `nav-004-operator-navigation`, `d25-p0516-shared-chrome-2026-11-30`). They are other lanes' dated
  evidence and are **reported, not edited**: the ratchet above is scoped to `docs/development/phase-3`
  on purpose. Those recipes do not need `damascus-textiles`, so their fixtures are not missing a
  store — but their `operator@example.test` and `merchant@example.test` steps silently did nothing,
  which is worth their owners' attention.
- **`seed-p2dev.php` itself is unchanged.** Its guard is correct and this lane did not touch
  `database/`. The silent-exit-0 behaviour belongs to `tinker --execute`, which is Laravel's.
