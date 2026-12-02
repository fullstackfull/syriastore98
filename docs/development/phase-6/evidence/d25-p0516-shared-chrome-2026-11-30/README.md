# `D-25` + `P05-16` — shared admin chrome: one colour pair, three tap targets

**2026-11-30 · branch `ws/p9-chrome` · `APP_DEBUG=false` on every run recorded here**

> **OWNER VISUAL ACCEPTANCE HAS NOT OCCURRED.** This directory *produces* the captures the owner's
> decision asks for. It does not record anyone accepting them, and nothing in it may be read as
> doing so. The acceptance is the owner's and nobody else's.

---

## 1. What the owner decided, and the cost they took with it

`docs/development/OWNER-DECISION-PACKAGE.md`, `DECIDED 2026-11-30 (batch six)`, the `D-25` + `P05-16`
row, quoted:

> **"Fix both — contrast now, tap targets now."** Repaint the ONE colour pair behind all 22
> remaining contrast findings (`span.dash-mtext` and the settings tab rail, 2.58:1 dark against a
> 4.5:1 floor, re-measured over 27 surfaces × 4 combinations, 108 of 108 cells, `APP_DEBUG=false`),
> and raise the three shared-chrome tap targets to the 44px floor (sidebar search 188×39, rail
> toggle 30×30, breadcrumb link 35×20). **The cost the owner accepted explicitly: this changes the
> appearance of every merchant's screen across all 70 modules**, so it needs AR/EN × light/dark
> captures before and after, and **the owner looks at them before it is called done** — that is part
> of the decision, not an engineering nicety.

Two numbers in that batch are the owner's rather than engineering's, and the 44px floor is one of
them. Nothing here derives it or argues it down.

---

## 2. The headline numbers

All ratios are from the **compositing text-node walk** — the instrument this project names, not a
colour probe. Both harnesses reuse `paintedBg`, `lum`/`ratio`, the `visible` predicate and the
by-ancestor `.phpdebugbar` exclusion from
`tests/Support/bin/measure-superadmin-premium-live.cjs`, which took them from
`docs/development/phase-2.5/tools/census-low-contrast-text.cjs`.

### `D-25` — the colour pair

| | before | after |
|---|---|---|
| **dark**, active sidebar label (`span.dash-mtext`) | `rgb(4,34,42)` on `rgb(51,93,168)` — **2.58:1** | `rgb(255,255,255)` on `rgb(51,93,168)` — **6.42:1** |
| **dark**, settings/profile tab rail (`a.list-group-item-action.active`) | `rgb(4,34,42)` on `rgb(51,93,168)` — **2.58:1** | `rgb(255,255,255)` on `rgb(51,93,168)` — **6.42:1** |
| **dark**, `.btn-primary` labels | `rgb(4,34,42)` on `rgb(51,93,168)` — **2.58:1** | passes; no `.btn-primary` finding in either harness's after-run |
| **light**, the same three | `rgb(255,255,255)` on `rgb(51,93,168)` — **6.42:1** | `rgb(255,255,255)` on `rgb(51,93,168)` — **6.42:1**, unchanged |

Light mode is **measured** unchanged, not assumed: `before/closeups/READINGS.txt` and
`after/closeups/READINGS.txt` record the same ink and the same fill for every light cell.

### `P05-16` — the three tap targets

Every figure below was **re-measured here before anything was changed**, in the running admin, as
both principals, in all four combinations. All three matched the owner's decision text.

| control | selector | before | after |
|---|---|---|---|
| sidebar search | `#sideBarsearch` | **188×39** (light-en) / **189×39** (the other three) | **174×44** / **175×44** |
| rail toggle | `#vertical-nav-toggle` | **30×30**, identical in all four | **44×44** |
| breadcrumb link | `a.ss-breadcrumb__link` | **34.97×19.5** (`Home`), **31.48–64.23 × 19** in Arabic, **38.86×22.09** on the dashboard trail | **44×44**, and ≥44 wide wherever the label is longer |

The search field gets **narrower** (189 → 175) because the rail toggle beside it grew by 14px in a
flex row whose field is `flex: 1 1 auto; min-width: 0`. 175px still clears the floor on the inline
axis by a wide margin; the axis that was failing was the block one.

---

## 3. Instrument A — the committed operator harness, unmodified

`node tests/Support/bin/measure-superadmin-premium-live.cjs --out …`
as `operator@example.test`, **31 surfaces × 4 combinations = 124 cells**.

| | before (`logs/operator-before.txt`) | after (`logs/operator-after.txt`) |
|---|---|---|
| measured | **124 of 124** | **124 of 124** |
| premise failures | 0 | 0 |
| unreachable | 0 | 0 |
| contrast findings | **48 in 3 groups** | **2 in 1 group** |

The before run's three groups:

| group | count | surfaces | selectors |
|---|---|---|---|
| DARK TEXT `rgb(4,34,42)` on `rgb(51,93,168)` **2.58:1** | 40 | 20 | `span.dash-mtext` · `a.list-group-item.list-group-item-action.border-0.active` |
| DARK CONTROL, the **same pair** | 6 | 2 | `button.btn.btn-primary` · `button.btn.btn-sm.btn-primary` |
| DARK TEXT `rgb(120,148,198)` on `rgb(216,244,247)` **2.66:1** | 2 | 1 | `a.alert-link` |

**46 of 46 findings carrying the `D-25` pair are closed. The 2 that remain are a DIFFERENT pair,
were present before the change, and are out of this slice's scope** — `a.alert-link` on
`/modules/add` is `--ss-brand-ontext-dark` on a light alert tint in dark mode. It is recorded here
rather than fixed, because repainting it is not the decision the owner took.

### The documented inventory of **22** is stale, and that is a finding rather than a discrepancy

`P06-06` records 22 findings over **27** surfaces, measured by slice 3 on 2026-11-26. This run finds
**46** of the same pair over **31** surfaces. Both are correct readings of different surface lists:

* slice 3's log covers 23 pages plus 4 modal fragments. `NAV-004` later added **four** more Tier A
  operator screens to the same harness — `/platform/verification`, `/platform/approvals`,
  `/platform/incidents`, `/platform/operations` — and `grep -o "^  /…"` over
  `gap-179-superadmin-ux-slice-3/measure-all-27-after.txt` confirms none of the four is in it.
* two of those four now render `.btn-primary` controls, because `seed-p2dev.php` seeds the rows
  (`kyc_verifications`, `operator_action_approvals`) that make their action buttons appear at all.
* the `.btn-primary` family was never in the inventory of 22 on either side, and the merchant side
  was never measured for it at all.

So the owner's "the 22 remaining findings are ONE colour pair" is right about the **pair** and
understates the **count**. The repair is the same either way, which is why this was carried out
rather than escalated — but the number in `P06-06` is not the number any future run will reproduce,
and the row is corrected accordingly.

---

## 4. Instrument B — the merchant harness, new in this slice

`node docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/measure-shared-chrome.cjs --out …`
as `merchant@example.test`, **10 surfaces × 4 combinations = 40 cells**.

| | before (`logs/merchant-before.txt`) | after (`logs/merchant-after.txt`) |
|---|---|---|
| measured | **40 of 40** | **40 of 40** |
| premise failures | 0 | 0 |
| unreachable | 0 | 0 |
| contrast findings | **28 in 2 groups** | **0** |
| target findings | **128** | **0** |
| verdict | FAIL | **PASS** |

Both before groups are the `D-25` pair: 20 TEXT findings on 8 surfaces
(`span.dash-mtext` · `span.card-badge.btn.btn-sm.btn-primary.btn-badge` · a bare `span` ·
`a.list-group-item.list-group-item-action.border-0.active`) and 8 CONTROL findings on 2 surfaces
(four `.btn-primary` shapes: *Manage Themes*, *Quick Add*, *Request Withdrawal*, *Filter*).

**Why a second harness exists rather than a wider run of the first.** The committed one hard-codes
`operator@example.test`, and the merchant's chrome takes a different branch —
`layouts/app.blade.php` reads `getAdminAllSetting()` for type `admin` and
`getSuperAdminAllSetting()` for everyone else — so an operator run says nothing about the merchant
side. `docs/development/phase-2.5/tools/audit-merchant-screens.cjs` would have served, except that
it hard-codes `REPO = '/home/user/syriastore98'`: run from a worktree it writes preview state into
another checkout's fixture. Instrument B takes `--repo`, `--email` and `--surfaces`, and it adds the
per-control target census, which no existing harness reports by control.

### Two surfaces were on Instrument B's list and are not

`/coupons` and `/support-ticket` answer **HTTP 404** on this fixture — their modules register no
routes without an `add_on_managers` row — and a 404 page renders no admin chrome at all: `dir` null,
`data-ss-theme` null, body `rgba(0,0,0,0)`, `#main-style-link` absent. They were **unmeasurable, not
clean**, and they produced 8 premise failures out of 40 before being replaced with two surfaces that
do render the chrome (`/finance`, `/product-brand`). `/finance` then answered **403** until
`docs/development/phase-2.5/tools/grant-dev-finance-permissions.php` was run on the fixture. Both
corrections are recorded in the harness beside its surface list rather than only here.

---

## 5. What the change is

Five edits, all of them in files this slice owns.

**`public/css/store-syria-ds.css`**

1. `--ss-onbrand: #ffffff` declared at the semantic root, beside `--ss-on-brand`, with the
   difference between the two grounds written where both names are visible together.
2. `--ss-tap-target-min: 2.75rem` declared as the owner's floor.
3. One dark-scoped rule re-pointing `--ss-on-brand` for the six selectors that carry the **host's**
   brand fill. It changes no `color` declaration anywhere: a custom property is resolved at the
   element that uses it, so re-declaring it on the element that carries the fill reaches the label,
   the icon and a button's inner span by inheritance — with no `!important` and no specificity war
   against `custom.css`'s `(0,6,3)` rules, which this slice does not own.
4. `.ss-breadcrumb__link`, `.ss-rail-toggle`, `.ss-chrome-search` and `.ss-chrome-search-row > i`
   raised to the floor.
5. The comment above the pre-existing `list-group-item.active` rule corrected in place: two of its
   three dark figures were computed against the wrong ground (see §6).

**`resources/views/partision/sidebar.blade.php`** — two design-system hooks, `ss-chrome-search` on
the input and `ss-chrome-search-row` on the row. They exist because
`DesignSystemStylesheetScopeTest` requires every selector in `store-syria-ds.css` to be confined by
an `.ss-` class or a `data-ss-` attribute, so the sheet may not name the host's `.sidebar-input
.form-control`; and the row needs its own hook because `custom.css` pins the magnifier at a literal
`top: 20px`, the centre line of the **old** 39px field.

### Why the token is re-pointed and not repainted

`--ss-on-brand` is the ink for `--ss-brand`, which in dark is the cyan `#2ac3e5`; `#04222a` on it is
7.92:1 and correct. The host chrome's fill is `--color-customColor`, the merchant's own brand,
defaulting to `#335da8`. **No single ink serves both grounds**: against the cyan the lightest ink
that exists reaches **2.09:1**, and against the blue the darkest ink that exists reaches **3.27:1**.
Those two bounds are asserted
(`SharedChromeBrandInkContrastTest::test_no_single_ink_can_serve_both_grounds`) so a later reader who
reaches for "just set `--ss-on-brand` to white" is stopped by a named test rather than by a comment.

`--ss-onbrand` is not a new mechanism. `layouts/app.blade.php`'s first-in-body script already
computed it — white or `#11181c`, whichever has the higher measured WCAG ratio against the
merchant's own `--theme-color` — and nothing in any stylesheet read it, because the declared name
carries one more hyphen. **All ten host presets plus the platform default clear 4.5:1 under that
rule**, asserted over the presets parsed out of `public/assets/css/style.css`, so the repair is
correct for every merchant rather than for the brand that happened to be measured.

---

## 6. Two findings this slice did not go looking for

**(a) The tab rail's repair had been recorded as 7.92:1 and measures 2.58:1.** The comment above
`[data-ss-theme="dark"] .dash-content .list-group-item.active` states that `--ss-on-brand` "gives
**7.92:1**" there. 7.92:1 is `#04222a` on the cyan, and this element is not filled from the cyan.
Measured on `/profile` in dark, compositing upwards:

```
own background  rgb(51, 93, 168)    <- --theme-color, the merchant's brand
ink before      rgb(120,148,198)    2.09:1   the figure the comment records, and it is correct
ink after       rgb(4, 34, 42)      2.58:1   NOT the 7.92:1 the comment records
```

So the earlier repair moved the ratio by 0.49 and still failed, while its own comment said it had
passed. The comment is corrected in place rather than deleted, in the convention that file already
uses, and the ratchet that holds the 7.92:1 figure
(`SuperAdminPremiumSurfaceTest::test_premise_the_design_systems_primary_pair_passes_where_the_hosts_fails`)
is untouched, because that figure is right about `.ss-btn--primary`, which really does sit on the
cyan.

**(b) `a.alert-link` at `/modules/add`, 2.66:1 in dark, both languages.**
`rgb(120,148,198)` on `rgb(216,244,247)` — `--ss-brand-ontext-dark` on a light alert tint that dark
mode does not re-tone. Present in the before run and in the after run, a **different** colour pair
from `D-25`'s, and therefore not this decision's to repaint. Recorded, not fixed.
**CLOSED 2026-12-01 — see "Not fixed here, and still open" at the end of this file.**

**(c) Light mode had the same shape of gap for a non-default brand — RAISED HERE, AUTHORISED, AND
CLOSED IN §9.** Because the one-hyphen miswiring made the F9 mechanism inert, light-mode chrome had
always painted plain `#ffffff` on the merchant's brand rather than the computed ink. That is 6.42:1
on the shipped `#335da8` and on five other presets, and below AA on the four where the script's rule
picks the near-black. The first arm of this slice left it alone, because the owner's decision named
the **dark** pair; this paragraph is what it recorded. The owner then authorised the extension the
same day — *"Extend the re-point to light mode now"* — and **§9 is that work**. The paragraph is
kept rather than rewritten away, because the sequence matters: the gap was found, named, left, and
then closed on a decision, and nothing here was repainted on an engineer's own judgement.

---

## 7. Reproducing

```bash
# APP_DEBUG=false and DEBUGBAR_ENABLED=false in .env FIRST. Every run here used that; the harnesses
# also count .phpdebugbar roots per surface and treat a non-zero count as a PREMISE FAILURE.
rm -f database/p2dev.sqlite && touch database/p2dev.sqlite
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite php artisan migrate --force
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('database/enable-p2dev-modules.php');"

# WITHOUT THESE THREE, SCREENS SILENTLY MEASURE THE PREVIOUS PAGE OR ANSWER 403
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php tests/Support/bin/grant-dev-operator-role.php
docs/development/phase-2.5/tools/grant-dev-harness-permissions.sh
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file \
    php docs/development/phase-2.5/tools/grant-dev-finance-permissions.php

touch storage/installed
docs/development/phase-2.5/tools/serve-dev.sh      # leave running

EV=docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30
node tests/Support/bin/measure-superadmin-premium-live.cjs --out $EV/after/operator
node $EV/measure-shared-chrome.cjs --out $EV/after/merchant
node $EV/capture-chrome-closeups.cjs --out $EV/after/closeups
```

> **`APP_ENV=local` ADDED TO THE `seed-p2dev.php` STEP, 2026-12-02 — IT WAS SILENTLY DOING NOTHING
> WITHOUT A `.env`.** `database/seed-p2dev.php:15` refuses outside `local`/`testing`, and
> `php artisan tinker --execute` prints that exception and **exits 0**. Measured on a clean
> database with no `.env` present, running this block exactly as it was printed: the seed step
> exits **0** having created nothing. `.env.example` carries `APP_ENV=local`, so this recipe was
> correct for a reader who had made a `.env` from it — which the block's own earlier steps tell
> them to do — and silently wrong for anyone without one. The prefix makes the step independent of
> `.env`, which is how this same block already treats every step it prefixes.
>
> **`enable-p2dev-modules.php` is deliberately NOT given the prefix.** It was read rather than
> assumed to share the guard: it has **no environment check at all** — it refuses on the database
> *filename* and on the fixture merchant being absent — so `APP_ENV` would change nothing there.


**`php artisan view:clear` between every transform.** Blade recompiles only when the source is
newer than the compiled file, so a revert whose mtime lands earlier renders the previous version —
measured in this repository in both directions, which is how a mutation once read as caught by a
test that never saw it.

### The before sets are revert proofs

`before/closeups/` was produced by restoring `public/css/store-syria-ds.css` and
`resources/views/partision/sidebar.blade.php` to their committed state with `git checkout --`,
clearing the compiled views, and re-running the same invocation — the technique
`gap-179-superadmin-ux-slice-3/README.md` records for the same purpose. `before/operator/` and
`before/merchant/` were taken on the unmodified tree before any edit existed.
`logs/falsification.txt` records the same reverted tree driven through the two Unit test files, and
`logs/restored.sha256` records that the restore was byte-for-byte.

### Falsifying the harnesses themselves

```bash
php docs/development/phase-2/tools/set-admin-preview-state.php 1 light ltr en operator@example.test
node tests/Support/bin/measure-superadmin-premium-live.cjs --combos dark-en --skip-state
node $EV/measure-shared-chrome.cjs --combos dark-en --skip-state
```

`--skip-state` writes nothing and still claims the combination it was asked for, so every premise
must fail and the run must report **0** findings. A harness whose dark pass silently measured the
light theme reads as a pass, which is a failure mode already recorded twice in this repository; the
flag exists so the assertion can be shown to bite.

---

## 8. Files

| | |
|---|---|
| `CAPTURE-MATRIX.md` | what every capture is — surface × locale × theme × principal, and the reading taken in that cell |
| `logs/operator-before.txt`, `logs/operator-after.txt` | Instrument A, 124 cells each |
| `logs/merchant-before.txt`, `logs/merchant-after.txt` | Instrument B, 40 cells each |
| `logs/falsification.txt` | both fix files reverted with `git checkout --`; the two Unit files re-run — **17 red, 14 green** |
| `logs/mutation-d25.txt` | ONLY the `D-25` override removed — **5 contrast tests red, all 15 target tests green** |
| `logs/mutation-p0516.txt` | the three target rules, **one component at a time** and then together — each single-component mutation reddens only its own control's tests |
| `logs/restored.sha256` | the restore, byte-for-byte |
| `before/operator/`, `after/operator/` | 124 full-page captures each, scale 1 — the "nothing else moved" set |
| `before/merchant/`, `after/merchant/` | 40 full-page captures each, scale 1 |
| `before/closeups/`, `after/closeups/` | 40 region captures each at `deviceScaleFactor: 2` — the set a person reads, with `READINGS.txt` beside it |
| `measure-shared-chrome.cjs` | Instrument B |
| `capture-chrome-closeups.cjs` | the close-up capture tool |

---

## 9. The light-mode arm — the same six selectors, the other appearance

**THE DECISION.** 2026-11-30, after finding (c) above was reported: *"Extend the re-point to light
mode now. Point the light-mode host-chrome selectors at the same per-merchant ink the dark fix now
uses. Merchants on those four presets get legible sidebar and tab-rail text instead of 2.19–3.66:1;
merchants on the other six see no change, because the script already picks white for them."*

### What light mode was actually doing

`--ss-on-brand` is `#ffffff` in light, so light chrome painted a flat white on **whatever** brand the
merchant chose. Measured over the eleven brands (ten `theme-N` presets parsed from
`public/assets/css/style.css`, plus the platform default), four were below AA: `theme-2` **2.19:1**,
`theme-8` **2.49:1**, `theme-3` **2.59:1**, `theme-6` **3.66:1**. The full table, both candidate inks
and the repaired figures are in `CAPTURE-MATRIX.md` §2A.

### The change — two rules, and the second one is the interesting one

```css
[data-ss-admin] <the same six selectors> {
    --ss-on-brand: var(--ss-onbrand, #ffffff);     /* the re-point, appearance-neutral */
}

[data-ss-admin] .dash-content .list-group-item.active,
[data-ss-admin] .dash-content .list-group-item-action.active {
    color: var(--ss-on-brand, #fff);               /* without this, the re-point is INERT here */
}
```

**`[data-ss-admin]`, NOT `[data-ss-theme="light"]`.** Measured: `data-ss-theme` is set **only** in
dark mode and reads `null` in light — every light cell of every `READINGS.txt` in this directory
records `theme=null`, and `layouts/app.blade.php` says the same in prose where it explains why
`data-ss-admin` exists at all. The obvious spelling would have parsed, satisfied a source census and
painted nothing. `data-ss-admin` is on the merchant shell's `<body>` and on nothing else, which is
also what keeps the rule off the storefront and guest layouts that load this same stylesheet.

**The dark rule is untouched, byte for byte.** The new rule is appearance-neutral, so it also covers
the dark admin shell, with the identical value — one answer in the overlap. Neither is redundant:
the dark rule reaches a dark page that is not the admin shell, and the new one reaches a light page
that is.

**THE SECOND RULE EXISTS BECAUSE THE RE-POINT ALONE REACHES FIVE FAMILIES OUT OF SIX.** The sidebar
families and `.btn-primary` take their ink from `custom.css` on an unconfined `body …` prelude, so
they read the token in both appearances. In light, the tab rail does not: Bootstrap inks
`.list-group-item.active` from `--bs-list-group-active-color` (`#ffffff`, declared on `.list-group`
in `public/assets/css/style.css`), which never looks at `--ss-on-brand`. The design system's own arm
for that element exists — and sits **inside the `P2.5-WAVE-31` span**, which
`DarkPageSurfaceTest::test_every_dark_arm_is_confined_to_the_page_and_cannot_reach_a_modal` requires
to be dark-confined, correctly, because a wider dark arm repaints the host's deliberately-white
modals. So it could not be widened where it stands and the light arm is a new rule outside the span.

### Why the six that already passed cannot move — a proof, not six measurements

The script returns whichever of `#ffffff` and `#11181c` has the **higher** ratio. The two are equal
at **4.23:1**, strictly below AA. So a brand white already cleared at 4.5:1 or better is necessarily
on white's side of that crossover and the script returns white for it — the identical value light
mode painted before. `test_the_script_rule_cannot_move_a_brand_that_white_already_cleared` asserts
the crossover and then checks the algebra against all eleven real brands.

### What was measured

| | before (tree at `d93525831`) | after |
|---|---|---|
| light cells whose ink follows `--ss-onbrand` | **0 of 22** | **22 of 22** |
| dark cells whose ink follows `--ss-onbrand` | 22 of 22 | 22 of 22 |
| ink on fill, every cell, both appearances | `rgb(255,255,255)` on `rgb(51,93,168)` → 6.42:1 | identical |
| close-up frames | 24 | 24, **all 24 byte-identical to `before`** |
| cells refused on a premise | 0 | 0 |
| `Unit` + `Contract` + `tests/Unit/Ui` + `tests/Feature/Ui` | — | see §9 of the commit message |

`APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`, asserted per cell: every cell reported `debugbar=0`.

**The captures are identical on purpose.** The fixture's merchant is on `#335da8`, where white
already wins, so "nothing moved" is the owner's third condition and an identical pair is the evidence
for it. What a merchant on `theme-2` would see is shown by the probe instead, which is the only part
of their screen this project can observe rather than compute.

### Nine presets are arithmetic, not rendering

The owner was offered a wider option including a browser render of all ten presets and **declined
it**. One brand is rendered — the platform default. The ten `theme-N` presets are computed by
`SharedChromeBrandInkContrastTest` from values parsed out of the host stylesheet. A colour typed into
the picker is covered by the *rule* and by nothing else, which is why the repair reads a computed
token rather than a lookup table. This limit was recorded in the first arm and is not closed here.

### The authorising brief's own figures were against the wrong ink

Its "after" column gave 7.57:1, 6.65:1, 6.39:1 and 4.53:1. Those are exact matches for **`#04222a`**
on those four grounds — the design system's dark brand ink, i.e. the value this whole slice exists to
stop painting on the host's brand fill. The script's near-black is **`#11181c`**, which gives
8.19:1, 7.19:1, 6.92:1 and 4.90:1; 4.90:1 is the figure `custom.css`'s own `F9` comment already
records as the worst case. The brief **understated** the repair on all four and no conclusion changes.
`test_the_four_repaired_brands_land_on_the_measured_figures` pins the measured column.

### The probe's instrument was wrong once, and the correction is recorded

The first `verify-light-repoint.cjs` mutated `--ss-onbrand` and read `getComputedStyle(el).color` in
the **same JS task**. A custom property recalculates immediately; a transitioned property does not,
and Bootstrap gives `.btn` a `transition: color .15s`. So the probe reported `.btn-primary` as NOT
WIRED on four **dark** cells where the committed fix does reach it, and reads at +120 ms caught it
mid-flight at `rgb(27,28,29)` and `rgb(203,203,204)` — wrong in two directions. The sidebar label has
no transition and followed exactly, which is what made a broken instrument look like a finding about
one family. The harness now suppresses transitions, mutates and reads in separate tasks, and carries
its own positive control: if the control does not follow, the cell's readings are **discarded**.
Both arms ran with 0 cells discarded. **There is no defect in the committed dark fix.**

### Not fixed here, and still open

~~`a.alert-link` at 2.66:1 on `/modules/add` — finding (b) above. A different colour pair, still out of
scope, still recorded rather than repainted.~~

**CLOSED 2026-12-01 by the PREMIUM-UI lane**, which has the browser harness this needed. Recording
it here rather than fixing it was the right call, and the reason is now measured: **the obvious
repair is INERT.** Reproduced first at exactly the ratio this run recorded — `#7894c6` on `#d8f4f7`
= **2.657:1** dark, against **6.156:1** in light where the vendored `.alert-info .alert-link` wins —
then three candidate undo arms were injected into the live page:

    A  undo arm, no !important            (0,4,3)   ->  2.657:1  INERT
    B  undo arm, WITH !important          (0,4,3)   ->  2.657:1  STILL INERT
    C  undo arm repeating the exclusions  (0,10,3)  ->  4.655:1  wins

`!important` against `!important` is decided by specificity, and the brand-ink arm is **(0,8,3)** —
`:not(.list-group-item.active)` contributes two classes. The repair is one `:not(.alert-link)` on
that arm in **both twins** (`public/css/{custom,rtl-custom}.css`), which is the remedy this very
sheet already applies to `.page-link` and `.list-group-item.active` and states the reason for; the
vendored ink then applies in dark too, at **6.156:1**, with no new rule and no new hex. All four
combinations PASS.

Evidence `docs/development/phase-2.5/evidence/alert-link-dark-2026-12-01/`; instrument
`docs/development/phase-2.5/tools/measure-alert-link-cascade.cjs`; pinned by
`tests/Unit/Ui/AlertLinkInkFollowsTheAlertTest.php`.

> **OWNER VISUAL ACCEPTANCE OF THIS ARM HAS NOT OCCURRED.** The captures and the readings are
> produced. Nothing in this file, in `CAPTURE-MATRIX.md` or in the commit records anyone accepting
> them.
