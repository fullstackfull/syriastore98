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
| `tests/Unit/Ui/StorefrontFixtureStoreSetIsReproducibleTest.php` | 4 tests, 16 assertions. (1) the tool declares the set once, as data; (2) an absent declared store reaches `$problems` and therefore `exit(1)`, and the refusal names `APP_ENV=local`; (3) `storefront-matrix.cjs`'s `FIXTURE_CUSTOMER` and `DECLARED_STORES` are the **same set in both directions**; (4) **no file under `docs/development/` may print a `seed-p2dev.php` invocation without `APP_ENV=local` in force** -- widened from `docs/development/phase-3/` on 2026-12-02 and made region-aware, see §6. Red on all four before the change; assertion (2) re-reddened by reverting the one `$problems[]` line. |
| `DECLARED_STORES` in `seed-storefront-fixture.php` | the five slugs, each with the tool that creates it and what a capture needs it for. Two of the five are **not** this tool's own creations, which is exactly why completeness could not be derived from what it creates. |

**Ratchet (4) has no exemption, including for this lane's own prose.** The tool's docblock quotes the
broken recipe with a `<that>/seed-p2dev.php` placeholder rather than the literal, because an
exemption is where the next broken recipe would hide.

## 5. What this does NOT close

- ~~**Five files outside Phase 03 print the same silently-failing chain**, reported not edited,
  with the ratchet scoped to `docs/development/phase-3` on purpose.~~ **TAKEN ON 2026-12-02 — and
  it was FOUR, not five. See §6.**
- **`seed-p2dev.php` itself is unchanged.** Its guard is correct and this lane did not touch
  `database/`. The silent-exit-0 behaviour belongs to `tinker --execute`, which is Laravel's.

---

## 6. THE RECIPES OUTSIDE PHASE 03 — four, not five, and one of my own findings was wrong

`4-OTHER-LANES-chain-as-printed.txt`, `5-OTHER-LANES-chain-corrected.txt`.

### 6a. `adm-002` WAS NOT AN OFFENDER. My line-based grep was unsound.

The 2026-12-01 report named **five** files. `adm-002-store-360-contrast-2026-12-01` is **correct and
always was**: it writes

```
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
```

— the prefix is on the **previous physical line of a shell continuation**, and both my `grep` and
the first version of the §4 ratchet tested each physical line in isolation. **A false positive
shaped exactly like the drift the check exists to catch**, and the second one this lane has produced
in two days (the other was `/active:…/` matching the tail of `inactive:`). Withdrawn, and `adm-002`
is now the ratchet's **control case**: a correct continuation that must stay green.

The check is now region-aware — it joins continuations into one logical line and also honours an
`APP_ENV=local` set earlier in the **same region** (the enclosing fenced block for Markdown, the
enclosing docblock for PHP), which models what a shell does rather than what a line looks like. It
is **not** an exemption list: no path is excused, and `APP_ENV=production` on the line still fails.
Proved in three directions: prefix removed → red naming the line; `adm-002`'s continuation →
green; `APP_ENV=production` → red.

### 6b. THE FOUR, AND THE CHAIN AS IT ACTUALLY BEHAVED

`PHASE-02-HANDOFF.md:1024`, `gap-179-superadmin-ux-slice-3`, `nav-004-operator-navigation`,
`d25-p0516-shared-chrome-2026-11-30`. Measured on a clean database with **no `.env`**, running each
block exactly as printed (`4-OTHER-LANES-chain-as-printed.txt`):

| step | result |
|---|---|
| `artisan migrate --force` | exit **0** |
| `tinker … seed-p2dev.php` | `RuntimeException … refuses to run outside local/testing`, exit **0** |
| `tinker … enable-p2dev-modules.php` | `REFUSED: the p2dev fixture merchant is absent`, exit **0** — it uses `return`, not `exit`, and tinker exits 0 |
| `php tests/Support/bin/grant-dev-operator-role.php` | `error: no user operator@example.test`, exit **3** |

**MY 2026-12-01 WORDING WAS HALF WRONG AND THE CORRECTION MATTERS.** I reported that their
*"`operator@example.test` / `merchant@example.test` steps silently did nothing"*. The **merchant**
step is silent (exit 0). The **operator** step is **not** — it exits **3** and names
`seed-p2dev.php` as the remedy. So the three Phase 06 recipes do stop a reader with `set -e`, one
step late. **`PHASE-02-HANDOFF.md` is the fully silent one**: it runs no operator-role step at all,
so nothing in its chain exits non-zero, `artisan serve` comes up against an empty database, and the
harnesses then measure a login page.

**AND ALL FOUR WERE CONDITIONALLY CORRECT.** Each block's own earlier steps tell the reader to
create or edit a `.env` (`key:generate --force # if .env is fresh`,
`ADD DEBUGBAR_ENABLED=false TO .env FIRST`), and `.env.example` carries **`APP_ENV=local`**. So for
a reader who made a `.env` from it, these recipes worked; for anyone without one they did not. The
prefix makes the step independent of `.env` — which is how three of the four **already** treat the
`grant-dev-operator-role.php` step, so the fix brings each block in line with itself.

### 6c. `enable-p2dev-modules.php` is DELIBERATELY NOT GIVEN THE PREFIX

Read rather than assumed to share the guard, because assuming a shared chain is the inference this
lane's own work refuted twice. `database/enable-p2dev-modules.php` has **no environment check at
all** — it refuses on the database *filename* and on the fixture merchant being absent. `APP_ENV`
would change nothing there, and adding it would be cargo-cult. Confirmed in the corrected run
(`5-OTHER-LANES-chain-corrected.txt`): that step succeeds **without** the prefix —
`BulkDelete: add_on_managers.is_enable=1 … owner=2 (type=admin)`.

All four steps now succeed: merchant seeded, module enabled, operator role created with 29
permissions and `operator_isAbleTo(Manage Plan)=true`.

### 6d. A TRAP THE CORRECTED RUN EXPOSED: THE TWO RECIPES ASSIGN DIFFERENT STORE IDS

All five of those files run `artisan migrate --force` with **no `--seed`**, so `DatabaseSeeder`
never issues `my-store` and `stylique`, and `seed-p2dev.php`'s `Damascus Textiles` is **store 1**
(measured: `seeded: merchant=2 store=1`). The Phase 03 recipe in §3 runs `migrate:fresh --seed`, so
the same store is **store 3**.

**Exactly one of those documents hard-codes a store id** — `adm-002` drives
`--surfaces /platform/stores,/platform/stores/1`, and `measure-superadmin-premium-live.cjs`
documents `1` as *"the fixture's only store"*. Running the Phase 03 recipe and then that harness
would photograph **`my-store`** under `adm-002`'s name and satisfy every premise the harness
asserts. Neither recipe is wrong; they are not interchangeable. The warning is recorded in
`adm-002` itself, and nowhere else, because it is the only Phase 06 evidence file that names an id.

### 6e. AND MY OWN WIDENING WAS INCOMPLETE IN THE OTHER DIMENSION — TWO LIVE HARNESSES

`6-CJS-harness-shape.txt`. An independent shell cross-check over **every** file type under
`docs/development/` — run precisely because §6a had just caught the check being unsound — found two
invocations the widened ratchet still could not see. **I had widened the DIRECTORY and left the
EXTENSION set at `md`, `php`, `sh`**, and `.cjs` is what nearly every harness in this project is
written in. Widening one dimension of a scope and not the other is the same shape as a repair that
stops at the edge of its measurement.

`docs/development/phase-2/tools/check-variant-persistence-live.cjs:16` and
`check-media-variant-lifecycle-live.cjs:72` are **not printed recipes — they are executable code**,
and that makes them worse:

```js
execFileSync('php', ['artisan','tinker','--execute',"require <the seeder>"], {
    cwd: REPO,
    env: Object.assign({}, process.env, { DB_CONNECTION:'sqlite', DB_DATABASE:…, CACHE_STORE:'file' }),
    stdio: 'pipe',
});
```

*(The seeder path is a placeholder, and that is the ratchet working on its author: quoting the
broken call verbatim here made the check name THIS file, correctly — a `.md` fenced block is a
recipe as far as a reader copying it is concerned. The same answer as the fixture tool's own
docblock, and for the same reason: an exemption is where the next broken recipe would hide.)*

Measured by reproducing that exact call shape on a freshly migrated throwaway database with no
`.env`: **`execFileSync` returns normally** — `tinker --execute` exits 0, so there is nothing for it
to throw on — **`stdio: 'pipe'` discards the `RuntimeException`**, and the database is left at
**`{"users":0,"stores":0,"variants":0}`**. `check-media-variant-lifecycle-live.cjs`'s own comment
beside that call reads *"Re-seed so the run starts from a known state whatever a previous run did"*:
that premise was **void**, the harness carried on against whatever a previous run had left, and the
evidence of the failure was thrown away rather than printed.

With `APP_ENV:'local'` added to the same env object and `stdio` unchanged:
**`{"users":6,"stores":2,"variants":8}`** — and 8 is the figure that matters, because
`check-variant-persistence-live.cjs` reads `product_variants` for `product_id` 1 and compares
BEFORE against AFTER.

**THE DETECTOR WAS WRONG THREE TIMES BEFORE IT WAS RIGHT, AND ALL THREE ARE RECORDED IN IT.**
`str_contains('APP_ENV=local')` missed the JS object form; adding `"APP_ENV: 'local'"` then missed
`APP_ENV:'local'` **without the space**, which is how one of those two files actually writes it — so
the ratchet reported a harness I had just fixed. It is now one regex over `APP_ENV` followed by `=`
or `:`, optional quotes and `local`, so the shell prefix, an `export` and both object spellings are
one rule, and `APP_ENV=production` still fails it. Proved on the `.cjs` forms in three directions:
no-space form removed → red; spaced form removed → red; set to `production` → red; restored → green.

**`.txt` is deliberately out of scope and that is not a path exemption.** A `.txt` in an evidence
directory is a **transcript** — the recorded output of a run, and for
`1-ARM-A-recipe-without-app-env.txt` that is a run made deliberately **without** `APP_ENV` in order
to measure what happens. Forbidding the broken command inside a transcript would forbid recording
the measurement. A transcript is evidence of what was run; a recipe is an instruction to run it, and
only the second is in scope.
