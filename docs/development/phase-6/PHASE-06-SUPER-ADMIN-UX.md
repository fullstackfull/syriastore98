# Phase 06 — premium Super Admin UX, slice 1

`GAP-179` / `P06-06`. Measured 2026-11-26.

> **This is engineering evidence, not a status claim and not an acceptance.** `CLAUDE.md` §4.1 names
> four states that must never be collapsed into one label. Nothing here is authorised to merge or
> release, and the requirement is **not** closed by this slice — §4 lists, by name and by count,
> what remains.

The requirement is *"premium Super Admin UX"*: the super-admin surfaces should reach the bar Phase
2.5 established for merchant surfaces, bilingual and contrast-checked. Phase 2.5 was explicitly
merchant-scoped — *"Premium Merchant Experience … premium UI/UX across merchant web and Flutter"* —
and its 295-row matrix covers merchant screens, so no operator screen has ever been measured.

This slice does two things, in this order: it **establishes the surface and measures it**, and it
**fixes the part of what it found that is this slice's**. The register row asked for the Phase 2.5
harness and its four-combination evidence rule to be reused rather than a second standard invented,
and they are: the state tool is Phase 2.5's `set-admin-preview-state.php`, and the contrast walk is
`census-low-contrast-text.cjs`'s compositing and WCAG arithmetic.

---

## 1. The surface, established by measurement

**Enumerated from the route table, not by eye.** `php artisan route:list --json` filtered on
`App\Http\Middleware\PlatformOperatorOnly` gives **37 routes**, of which **19 are GET**; removing
the export and per-record action endpoints (`platform/analytics/export`, `order_approve/{id}`,
`refund/{id}/{user_id}`, the Lynomia POST/DELETE operations, the two `zid/{storeId}` closures)
leaves the page-rendering ones. To those are added the screens production's `super admin` role is
granted — `App\Models\Utility::addNewData()`'s `$superadminNewPermission`, 29 names — because those
are the shared screens whose *content* for the operator is the platform's own data.

**24 surfaces, in three tiers:**

| tier | what it is | n |
|---|---|---|
| **A** | operator-exclusive: carries `PlatformOperatorOnly`, so no merchant can reach it and Phase 2.5 cannot have covered it | 8 |
| **B** | shared `layouts.app` chrome, operator content: every tenant's stores, the subscription plans, the platform's own settings, the Add-on Manager | 13 |
| **C** | modal fragments: `@extends`-less partials that `data-ajax-popup="true"` loads into a dialog | 3 |

Tier A: `/platform/revenue`, `/platform/resources`, `/platform/analytics`,
`/platform/documentation`, `/platform/site-content`, `/platform/site-content/{page}`,
`/plan-coupon`, `/super-admin/lynomia-integration`.

Tier B: `/dashboard` (the operator branch, `superadmin/dashboard.blade.php`), `/plan`,
`/plan/create`, `/plan-request`, `/stores`, `/stores/create`, `/users`, `/setting`, `/countries`,
`/currency`, `/modules/list`, `/modules/add`, `/profile`.

Tier C: `users/create`, `plan-coupon/create`, `store/user-create`.

### 1.1 Three things the enumeration found that a guess would not

**(a) THE OPERATOR'S SIDEBAR HAS THREE ITEMS.** Signed in as `operator@example.test` on the
untouched dev fixture, the whole navigation is Dashboard, Lynomia Chat Integration and Add-on
Manager. The sidebar is permission-driven and `CLAUDE.md` records that there is no super-admin
bypass: `isAbleTo()` alone refuses the platform operator. So the operator's reachable surface is
far wider than the operator's *navigable* surface, and crawling the chrome would have found 3
screens where the route table finds 24.

**(b) THE DEV FIXTURE'S OPERATOR HOLDS NO ROLE AT ALL, AND THAT MAKES A HARNESS LIE.**
`database/seed-p2dev.php` creates the operator with `type = 'super admin'` and no Laratrust role;
the fixture's two roles both belong to the merchant. Six operator screens then answer
`redirect()->back()` — **HTTP 200, a fully rendered page, and it is the PREVIOUS screen**:

```
/plan-coupon        -> 200, final URL /platform/site-content
/plan-coupon/create -> 200, final URL /platform/site-content
/modules/list       -> 200, final URL /super-admin/lynomia-integration
/plan               -> 200, final URL /super-admin/lynomia-integration
/plan/create        -> 200, final URL /super-admin/lynomia-integration
/plan-request       -> 200, final URL /super-admin/lynomia-integration
```

A harness that checks the status code photographs the predecessor and reports a pass — the failure
`serve-dev.sh` records for the merchant ("eleven distinct images from seventeen, every row
reporting ok"), reproduced on the operator. `tests/Support/bin/grant-dev-operator-role.php` gives
the fixture operator exactly the 29 permissions `Utility::addNewData()` grants in production,
verbatim; it weakens no gate and invents no permission name. With it, 24 of 24 surfaces are
genuinely reachable. The harness compares the final URL with the requested one and counts a
mismatch as a failure, not a pass.

**(c) THE THREE TIER-C FRAGMENTS CANNOT BE MEASURED BY NAVIGATING TO THEM.** A direct GET of
`/users/create`, `/plan-coupon/create` or `/stores/user/create` answers 200 with a form and **no
document chrome at all** — `data-ss-theme` null, body background `rgba(0,0,0,0)`,
`#main-style-link` absent, `lang` and `dir` null. The first baseline run produced twelve premise
failures for them, three surfaces × four combinations, which is the correct outcome for a
navigation and the wrong question. They are opened in their dialog on the parent screen instead,
and the dialog must really contain fields before anything is measured.

---

## 2. The instrument, and the one flag that makes it lie on purpose

`tests/Support/bin/measure-superadmin-premium-live.cjs`. Signs in as the operator, writes the
theme/direction state server-side, and for each surface × combination walks three censuses — body
text (4.5:1, 3:1 for large), control labels (4.5:1), and icon-only controls (3:1, WCAG 1.4.11
non-text) — then captures the page.

**THE ADMIN THEME IS A SETTING, NOT `prefers-color-scheme`.** It is `cust_darklayout` choosing
`style-dark.css`, so Playwright's colour-scheme emulation changes nothing and yields two identical
"light" captures — already recorded here twice. A dark pass must observe `data-ss-theme="dark"`,
the dark host sheet in `#main-style-link`, **and** a body background of exactly `rgb(34,36,44)`; a
light pass must observe none of those. A mismatch refuses to measure.

**That assertion is proved to be falsifiable, which is the point.** `--skip-state` claims the
combination it was asked for and writes nothing:

```
php docs/development/phase-2/tools/set-admin-preview-state.php 1 light ltr en operator@example.test
node tests/Support/bin/measure-superadmin-premium-live.cjs --combos dark-en --skip-state
```

```
measured (surface x combo) 0 of 24
premise failures        24
   ! dark-en /platform/revenue: data-ss-theme=null expected "dark"; body background
     rgb(249, 250, 251) expected rgb(34, 36, 44); main stylesheet .../style.css is not a dark sheet
   ... 23 more
contrast findings       0 in 0 groups
```

Without the premise, that run reports **zero contrast findings** and reads as a pass.

### 2.1 Two counting faults in the harness's own first draft, both corrected

Recorded because both inflate an inventory, which is the one number this slice owes.

- **Anything whose class contains `btn`** reported **141 failing controls** across six surfaces in
  one combination, every one a container (`div.btn-group.card-option`, `div.dataTable-botton`, the
  stores screen's `all-button-box` wrapper — `\bbtn\b` matches inside `btn-group` because the
  hyphen is a word boundary) or an icon-only control whose inherited `color` paints nothing. A
  control is now an interactive element with a button class and its own rendered text.
- **A button with a bare text label qualified for both the text and the control walk**, so the same
  pixel was two findings. The text walk now yields it.

The icon census earned its place twice over, and once by a **negative** result: the icon-only
primary buttons are painted `rgb(255,255,255)` on `rgb(51,93,168)` — 4.68:1 — because the host
overrides the glyph colour, so they are **not** part of the defect and were not "fixed" for credit.
It did find seven real icon failures on `/countries` and `/plan`.

---

## 3. The baseline, and what this slice closed

```
surfaces requested         24
combinations               4 (light-en, dark-en, light-ar, dark-ar)
measured (surface x combo) 96 of 96
premise failures           0
unreachable                0

BEFORE   contrast findings  388 in 21 groups
AFTER    contrast findings   98 in 16 groups
```

Full logs: `evidence/gap-179-superadmin-ux/measure-before.txt` and `measure-after.txt`.

### 3.1 The named defect — the host's primary button at 2.58:1

`public/assets/css/style-dark.css` paints `.btn-primary` as
`--bs-btn-color: var(--theme-color)` over `--bs-btn-bg: var(--third-color)`, which in the dark
admin resolves to **rgb(4,34,42) on rgb(51,93,168) = 2.58:1** against 4.5:1.

It is known and pre-existing: `public/css/store-syria-ds.css:5640` records the same two colours at
2.63:1 on the merchant order grid, and `resources/views/platform/content/edit.blade.php` records
2.58:1 on that screen and had already moved to `.ss-btn--primary`. **That precedent is followed,
not re-argued.** `.ss-btn--primary` reads `--ss-brand` / `--ss-on-brand`, so it is correct in both
themes by construction — measured **7.92:1** in dark (rgb(4,34,42) on rgb(42,195,229)) and
**6.42:1** in light (white on rgb(51,93,168)).

**AND THE DEFECT IS DARK-ONLY, WHICH WAS MEASURED RATHER THAN ASSUMED.** With one control put
back on the host fill and the theme set to light, the host paints it `rgb(255,255,255)` on
`rgb(51,93,168)` — **6.42:1**, which is byte-identical to what `.ss-btn--primary` paints in light,
because `--ss-brand` in a light scope resolves to that same blue. So the two buttons differ in
light not at all; the host's dark sheet swaps the INK to `--theme-color` while keeping a dark-blue
fill, and that single substitution is the whole 2.58:1. It is also why no `.btn-primary` control
failed in either light direction in the baseline, and why the evidence folder keeps dark-only
captures for the three button screens.

**Seven controls were measured failing, in each of the two dark directions — all seven now
7.92:1:**

| screen | control | label |
|---|---|---|
| `/plan/create` | `input.btn.btn-badge.btn-primary.ms-2` | Create |
| `/stores` | `a.btn.btn-sm.btn-primary.btn-icon` | Sub Domain |
| `/stores` | `a.btn.btn-sm.btn-primary.btn-badge.btn-icon` | Custom Domain |
| `/stores/create` | `input.btn.btn-primary.btn-badge` | Create |
| `/modules/list` | `a.btn.btn-primary.btn-badge` | Buy More Add-on |
| `/plan-coupon#create` | `input.btn.btn-badge.btn-primary.mx-1` | Create |
| `/stores#user-create` | `input.btn.btn-badge.btn-primary.mx-1` | Create |

**30 source conversions were made across 12 views, and only 7 of them closed a measured failure.**
The other 23 are the same control class on screens, tabs or branches this fixture does not render —
`/countries`' state and city tabs, `/modules/list`' mobile-app panel, `plans/index`'s
Subscribe / Start Free Trial (merchant-facing branches the operator does not see). They would
measure 2.58:1 identically if reached, which is why converting them is right; **this document does
not claim measured proof for them**, and that distinction is the reason the number is stated twice.

**Five of the 30 went to `.ss-btn--secondary`, not `--primary`**: the AI "Generate" buttons on
`plans/create`, `store/create` and `store/user-create`. `resources/views/category/create.blade.php`
is the precedent for exactly that control and uses `--secondary`, because the screen's real primary
action is its submit button and two primaries on one form is itself the premium-bar failure.

**Three `btn-primary` occurrences were deliberately left, each with an argument** (declared in
`SuperAdminPremiumSurfaceTest::DECLARED_NON_CONTROL_EXCEPTIONS`, all in `plans/index`):

- the active-plan ribbon `<div class="… plan-active-status btn-primary">` carries no `btn` token;
  `btn-primary` is a colour hook for a wrapper, and the chip inside it paints its own ink;
- two `<p class="… btn btn-primary w-100 text-success">Expired</p>` status notices, where
  `text-success` already overrides the ink — so they are not the 2.58:1 defect, and dressing an
  expiry notice as the screen's one primary action would be a worse answer than leaving it. They
  belong on `.ss-badge--danger`, which is a semantic change to a merchant-visible screen.

### 3.2 The Add-on Manager's status chip — 268 of 388 findings

`<span class="badge bg-danger">Disable</span>`, once per module. Measured on the rendered page:
**67 chips in the `Disable` state** and one in `Enable` (the fixture enables `BulkDelete`), so the
danger chip alone accounts for 67 findings per theme per direction:

| | |
|---|---|
| light | rgb(216,0,39) on rgb(255,222,228) — **4.26:1** × 134 (67 chips × 2 directions) |
| dark | rgb(216,0,39) on rgb(129,96,108) — **1.03:1** × 134 |

The host paints `.badge.bg-danger` as a soft tint; on the dark card that tint composites to a muddy
mauve the red ink disappears into. **One span is 69% of every contrast failure on the entire
operator surface.** Now `.ss-badge .ss-badge--danger` / `--success`: measured **9.06:1** in dark
(rgb(243,169,164) on rgb(44,20,19)) and the red-800 / red-50 pair in light. Counted on the
rendered page afterwards: 67 `.ss-badge--danger`, 1 `.ss-badge--success`, **0** `.badge.bg-danger`
or `.badge.bg-success` left.

**`bg-danger` and `bg-success` are REMOVED, not joined** — the one place this project's "add a DS
class, never substitute" rule does not apply. Those utilities carry `!important`, so an
`.ss-badge--danger` beside one changes nothing and the 1.03:1 would survive a change that looked
complete. A mutation pins exactly that: *"module status chip keeps bg-success BESIDE the DS class"*
is CAUGHT.

### 3.3 `/platform/resources` — the storage paths

A bare `<code>`, painted by Bootstrap at `#e83e8c`: **3.65:1** light, **4.05:1** dark. Both fail,
and the dark figure failing by *less* is why it survived — it reads as merely dim, and the light
page was never the one anybody looked at. There is no merchant counterpart to this screen, so
Phase 2.5 could not have found it. Now `.ss-code` (`--ss-fg` over `--ss-surface-sunken`, both
re-theming): grey-900 on grey-100 in light, `#e8eaed` on `#1f232a` in dark. The rule is refused a
hex literal by test, because a literal is precisely what the rule it replaces does wrong.

### 3.4 Per-surface, before → after

`t` = body text, `c` = control label, `i` = icon. Four combinations, left to right:
light-en, dark-en, light-ar, dark-ar.

| surface | before | after |
|---|---|---|
| A `/platform/revenue` | 0/0/0 · 0/0/0 · 0/0/0 · 0/0/0 | unchanged, already clean |
| A `/platform/resources` | 2/0/0 · 2/0/0 · 2/0/0 · 2/0/0 | **0/0/0 in all four** |
| A `/platform/analytics` | 0/0/0 × 4 | unchanged, already clean |
| A `/platform/documentation` | 0/0/0 × 4 | unchanged, already clean |
| A `/platform/site-content` | 0/0/0 × 4 | unchanged, already clean |
| A `/platform/site-content/home` | 0/0/0 × 4 | unchanged, already clean |
| A `/plan-coupon` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged (the 1 is the shared sidebar) |
| A `/super-admin/lynomia-integration` | 1/0/0 · 2/0/0 · 1/0/0 · 2/0/0 | unchanged — vendored |
| B `/dashboard` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged (shared sidebar) |
| B `/plan` | 6/0/0 · 14/0/1 · 6/0/0 · 14/0/1 | unchanged — §4 |
| B `/plan/create` | 4/0/0 · 5/**1**/0 · 4/0/0 · 5/**1**/0 | 4/0/0 · 5/**0**/0 · 4/0/0 · 5/**0**/0 |
| B `/plan-request` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged (shared sidebar) |
| B `/stores` | 0/0/0 · 1/**2**/0 · 0/0/0 · 1/**2**/0 | 0/0/0 · 1/**0**/0 · 0/0/0 · 1/**0**/0 |
| B `/stores/create` | 0/0/0 · 0/**1**/0 · 0/0/0 · 0/**1**/0 | **0/0/0 in all four** |
| B `/users` | 0/0/0 × 4 | unchanged, already clean |
| B `/setting` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged — see §3.5 |
| B `/countries` | 0/0/**3** · 1/0/**3** · 0/0/**3** · 1/0/**3** | unchanged — §4 |
| B `/currency` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged (shared sidebar) |
| B `/modules/list` | **67**/0/0 · **68**/**1**/0 · **67**/0/0 · **68**/**1**/0 | **0**/0/0 · **1**/**0**/0 · **0**/0/0 · **1**/**0**/0 — the dark 68th, and the 1 that remains, is the shared sidebar |
| B `/modules/add` | 0/0/0 × 4 | unchanged, already clean |
| B `/profile` | 0/0/0 · 1/0/0 · 0/0/0 · 1/0/0 | unchanged (shared sidebar) |
| C `/users#create` | 0/0/0 × 4 | unchanged, already clean |
| C `/plan-coupon#create` | 0/0/0 · 0/**2**/0 · 0/0/0 · 0/**2**/0 | 0/0/0 · 0/**1**/0 · 0/0/0 · 0/**1**/0 |
| C `/stores#user-create` | 0/0/0 · 0/**1**/0 · 0/0/0 · 0/**1**/0 | **0/0/0 in all four** |

### 3.5 A conversion with no measured effect, found by identical captures

`setting/index.blade.php:283` carried `class="btn btn-primary"` and was converted with the rest.
The before and after full-page captures of `/setting` then came back **byte-identical** —
sha256 `5c348c85daf08704` on both sides, dark-en and dark-ar. The reason is in the markup: that
button sits inside `<div id="delivery-syria-content" style="display: none;">`, so it has never been
rendered. It measured 0×0 in the browser, it was never among the failing controls, and the
conversion changed not one pixel. The visible "Save Changes" on that screen is fetched into the tab
panel by AJAX from a different file and was already on `.ss-btn--primary` from Phase 02.

**Those two identical captures are kept in the evidence rather than quietly dropped, because the
identical hash is the finding.** It is also why `tests/Feature/Platform/SuperAdminPrimaryActionRendersTest.php`
exists beside the source census: a class on markup nobody sees satisfies a source census and
changes nothing on screen.

---

## 4. What this slice did NOT fix — 98 findings, every one named

Nothing here is deferred by an owner decision; all of it is open.

> **SUPERSEDED AS A STATUS, KEPT AS THE INVENTORY (2026-11-26, slice 3).** This table is slice 1's reading and is left verbatim, because it is the only place the 98 are enumerated. **It is no longer the state of the branch:** §14 re-measures all nine groups and finds **76 closed, 22 open as `D-25`, and 2 open** — those 2 taken by slice 3, together with **22 more that §4 never counted** on two surfaces it never measured (§15). The `LynomiaChat` row in particular was closed by `5be3602bd` on the same day. §14 is the current figure; this table is what the figure is counted against.

| n | surfaces | finding | why not in this slice |
|---|---|---|---|
| **22** | 11 (`/plan-coupon`, `/super-admin/lynomia-integration`, `/dashboard`, `/plan`, `/plan-request`, `/stores`, `/setting`, `/countries`, `/currency`, `/modules/list`, `/profile`) | **dark 2.58:1**, rgb(4,34,42) on rgb(51,93,168) — `span.dash-mtext` (the ACTIVE SIDEBAR ITEM) and `a.list-group-item…active` (the settings tab rail). The same colour pair as the named defect: the host uses `--third-color`/`--theme-color` for active states too | **This is `D-25`.** **FILE LIST CORRECTED 2026-11-26:** this said `layouts/app.blade.php` and `partision/sidebar.blade.php`; measured, **`sidebar.blade.php` contains `dash-mtext` ZERO times** — the three files that carry it are `layouts/app.blade.php`, `partision/menu-tree.blade.php` and `partision/menu-zones.blade.php`, and a fourth site is not a Blade file at all (the admin chrome builds the same host fill inside a JavaScript template string). All three are named in the tests holding the exclusion, so **if this document and those tests ever disagree, the tests are the measured ones.** They render on every merchant screen and across all 70 vendored modules. The owner's standing instruction reserves the general theme change; a Phase 06 slice must not take it |
| **40** | `/plan`, `/plan/create` | `.text-danger` at pure `rgb(255,0,0)` — **4:1 light, 3.56:1 dark**. Fails in BOTH themes | Merchant-visible plan screens; small and safe, but it is a second colour decision and belongs with the rest of the plan card below rather than split across two slices |
| **12** | `/plan` | rgb(128,129,145) on rgb(41,42,51) — **3.71:1** dark, on the plan card's figures ("Unlimited", "Products", "Store", "Users"). The dark theme's own muted grey, the same colour Phase 2.5 recorded | same — the plan card wants one pass, not four |
| **12** | `/countries` | the DataTables tool buttons: `btn-light-danger` **2.66:1 / 1.30:1**, `btn-light-info` **1.73:1 / 1.15:1**, `btn-light-warning` **1.74:1 / 1.16:1** (light / dark, icon floor 3:1) | **The repair already exists and is reuse, not new work:** `.ss-dt-card-body` fixes exactly these on merchant grids. `country/index.blade.php` carries ~100 lines of its own inline `<style>` for this table, so wrapping it interacts with all of that and needs its own capture round |
| **4** | `/super-admin/lynomia-integration` | `span.badge.bg-warning` **1.68:1** light; `a.nav-link.active` **2.41:1** dark | `packages/workdo/LynomiaChat` — first-party per `CLAUDE.md`, but another workstream's file |
| **2** | `/plan` | `li.d-flex` rgb(51,93,168) on rgb(41,42,51) — **2.22:1** dark ("-1MB Storage") | with the plan card. Note the string itself is also wrong: a plan with unlimited storage prints `-1MB` |
| **2** | `/plan/create` | `span.input-group-text.bg-transparent` **1.1:1** dark (the "MB" suffix) — the body's default ink on a dark card | with the plan card |
| **2** | `/plan` | `a.btn.btn-sm.btn-info` glyph: white on rgb(232,248,255) — **1.09:1** dark, against the 3:1 icon floor | the host's soft `btn-info` in dark, the same family as the `/countries` tools |
| **2** | `/plan-coupon#create` | `button.btn.btn-outline-primary` "Generate" — **3.07:1** dark, rgb(120,148,198) on the dialog's white sheet | `.ss-btn--secondary` is the repair; the dialog stays white in dark by the Phase 2.5 A-01/A-02 decision, so this needs that decision re-read rather than assumed |

**Also measured and recorded rather than fixed, outside the 98:**

- **`resources/views/layouts/app.blade.php:894`** builds a product-attribute control by string
  concatenation inside a `<script>`:
  `'<a href="#" class="btn btn-sm btn-primary add_attribute btn-badge" …'`. It is a `btn-primary`
  on a control a **merchant** uses, in the one file that reaches all 70 vendored modules — `D-25`
  again. It is in the HTML of every admin page as JavaScript source and paints nothing on an
  operator screen (`document.querySelectorAll('.btn-primary').length` really is 0 on
  `/platform/resources`), which is why the Feature test strips `<script>` blocks before asserting.
- **`/currency-rates` answers HTTP 500** on the dev fixture (79,883-byte page for `/currency`,
  512,126-byte error page for `/currency-rates`). It is a GATE F table and not a UX finding;
  recorded so the next reader does not take it for one.
- **The body's own default foreground in dark is `rgb(41,50,64)` on `rgb(34,36,44)` — 1.09:1.**
  Every legible figure on a dark admin page is legible because something overrode it. Any element
  that forgets to is invisible, which is the mechanism behind two of the rows above.

---

## 5. Evidence

| | |
|---|---|
| the instrument | `tests/Support/bin/measure-superadmin-premium-live.cjs` |
| the fixture's operator role | `tests/Support/bin/grant-dev-operator-role.php` |
| source census + arithmetic | `tests/Unit/Ui/SuperAdminPremiumSurfaceTest.php` — 14 tests, 103 assertions |
| rendered-page contract | `tests/Feature/Platform/SuperAdminPrimaryActionRendersTest.php` — 4 tests, 26 assertions |
| before / after logs | `evidence/gap-179-superadmin-ux/measure-{before,after}.txt` |
| captures | `evidence/gap-179-superadmin-ux/{before,after}/` — see that folder's `README.md` for which combinations are kept and why |

### 5.1 Failing first, then reverted

`SuperAdminPremiumSurfaceTest` on the unchanged tree: **8 premises pass, 5 ratchets fail, 1
arithmetic test passes.** The premises passing first is what makes the ratchets worth anything —
the defect's mechanism and the fix's basis are both measured before either is touched.

Then every half of the fix was reverted through `tests/Support/bin/mutate.py` (which restores mtime
and runs `view:clear`, because a stale compiled Blade reverses a mutation result):

```
CAUGHT   store/index "Custom Domain" back on the host primary fill
CAUGHT   setting/index "Save Changes" back on the host primary fill
CAUGHT   plan-coupon/create submit back on the host primary fill
CAUGHT   module/index "Buy Now" back on the host primary fill
CAUGHT   currency/index primary action deleted rather than converted
CAUGHT   module status chip back on the host bg-danger utility
CAUGHT   module status chip keeps bg-success BESIDE the DS class (the !important trap)
CAUGHT   platform/resources path back to a bare <code>
CAUGHT   .ss-code declares a literal hex instead of a token
CAUGHT   the DS primary button stops reading the brand token
ALL CAUGHT

CAUGHT   platform/resources path back to a bare <code> (rendered, not source)
CAUGHT   the content editor regresses to the host primary fill
CAUGHT   the content editor emits a btn-primary somewhere on the page
CAUGHT   the page-shell premise is fed a screen that is not the admin shell
ALL CAUGHT
```

**The last mutation of the first set SURVIVED on its first run, and that is the entry worth
reading.** `test_premise_the_design_systems_primary_button_reads_the_brand_tokens` asserted only
that `var(--ss-brand)` appeared somewhere in the block — and `.ss-btn--primary` declares that token
twice, on `background` and on `border-color`. Replacing the **fill** with a literal `#335da8`,
which is exactly the host colour this slice exists to get away from, left the border's token behind
and the test passed. A ratchet that cannot tell a fill from a border would have let the defect back
in under its own fix. The assertion now matches by property and refuses a hex in the block at all.

### 5.2 The live harness, reverted too

One control put back on the host fill, `view:clear`, re-measured:

```
before revert  /stores dark-en  control-fail=0/5  .btn-primary=0  .ss-btn--primary=5   findings 1
after  revert  /stores dark-en  control-fail=1/5  .btn-primary=1  .ss-btn--primary=4   findings 2
               CTRL 2.58:1 (needs 4.5) rgb(4,34,42) on rgb(51,93,168)
                    a.btn.btn-sm.btn-primary.btn-badge.btn-icon  "Custom Domain"
restored       /stores dark-en  control-fail=0/5  .btn-primary=0  .ss-btn--primary=5   findings 1
```

The remaining 1 is the shared sidebar's active item, §4's first row.

### 5.3 Suites run

| | |
|---|---|
| `tests/Unit/Ui` (1,563 tests) | **pass**, 10,827 assertions |
| `tests/Feature/Platform` (289) | **pass** |
| `tests/Feature/Ui` + the 5 affected `Feature/Merchant` files (87) | **pass** |
| `tests/Feature/Security` (5 affected files) + `Feature/Tenancy/BulkDeleteAuthorizationTest` (100) | **pass** |
| `tests/Unit/Saas` + `tests/Unit/Dashboard` (23) | **pass** |
| `tests/Unit/Merchant/ArabicUiCoverageTest` (3) | **pass** |

The full Unit, Contract and Feature suites were **not** run here; they are the integration gate,
not a slice's.

---

## 6. Bilingual

Every combination was measured in **ar/rtl** as well as **en/ltr**, and the Arabic captures are
part of the evidence. **This slice adds no new user-facing string**: every label it touched was
already `__()`-wrapped, and the changes are class attributes and one CSS rule. `ArabicUiCoverageTest`
passes unchanged.

The converted controls were read back in Arabic — "إضافة كوبون", "إضافة عملة", "النطاق الفرعي",
"نطاق مخصص", "عرض القائمة", "إنشاء مستخدم جديد", "إنشاء خطة جديدة", "احفظ التغييرات",
"إنشاء بلد", "أوقف" — at the same 7.92:1 / 6.42:1 as the English ones, which is expected and was
checked rather than assumed.

`.ss-code` sets `unicode-bidi: isolate` and **no `dir`**: a filesystem path is Latin inside an
Arabic sentence, and isolation is what stops a trailing slash jumping to the wrong end of the line
in the RTL build.

---

# Slice 2 — the subscription plan screens and the country grid's tools

Measured 2026-11-26, after slice 1 (`3408a4fd`). §1–§6 above are slice 1 and are unchanged.

> Still engineering evidence only. `GAP-179` is **not** closed by this slice either; §11 names what
> remains, with counts.

## 7. A surface slice 1 never measured, and what was hiding on it

**`/plan/{id}/edit` was not one of slice 1's 24 surfaces, so `plans/edit.blade.php` was never
measured — and it still carried an `input.btn.btn-primary.ms-2` "Update" at 2.58:1, the exact
defect slice 1 existed to close, plus an unconverted AI button.** Comment-stripped, that file is
`plans/create.blade.php` with different indentation and quote style: the same four `.text-danger`
notes and the same `.input-group-text`. Fixing one of a byte-similar pair and measuring only that
one is how a defect survives its own repair.

The surface is in the live harness now, and adding `resources/views/plans/edit.blade.php` to
`SuperAdminPremiumSurfaceTest::OPERATOR_VIEWS` made **slice 1's own ratchet fail and name both
controls** — which is how it should have been found.

Adding that one surface took the measured baseline on these screens from 74 findings to **94**.

## 8. The baseline and the result

```
surfaces                   /plan  /plan/create  /plan/1/edit  /countries
combinations               4 (light-en, dark-en, light-ar, dark-ar)
measured (surface x combo) 16 of 16
premise failures           0
unreachable                0

BEFORE   94 findings in 14 groups
AFTER     4 findings in  1 group    (the shared sidebar only — D-25, excluded)
```

| surface | before (t/c/i, light-en · dark-en · light-ar · dark-ar) | after |
|---|---|---|
| `/plan` | 6/0/0 · 14/0/1 · 6/0/0 · 14/0/1 | 0/0/0 · **1**/0/0 · 0/0/0 · **1**/0/0 |
| `/plan/create` | 4/0/0 · 5/0/0 · 4/0/0 · 5/0/0 | **0/0/0 in all four** |
| `/plan/1/edit` | 4/0/0 · 5/**1**/0 · 4/0/0 · 5/**1**/0 | **0/0/0 in all four** |
| `/countries` | 0/0/**3** · 1/0/**3** · 0/0/**3** · 1/0/**3** | 0/0/0 · **1**/0/0 · 0/0/0 · **1**/0/0 |

The four that remain are `span.dash-mtext`, the sidebar's active item, two on `/plan` and two on
`/countries`. **90 of 90 addressable findings closed.**

## 9. THE FINDING THAT MATTERS MOST: two of the three repairs were inert on the first attempt

The obvious repair is to put the design system's tone class on the element that is failing. **It
did not work, and the re-measurement said so in the clearest possible way** — the same colours and
the same ratios came back, now reported under `.ss-text-danger` and `.ss-muted` selectors:

```
DARK TEXT rgb(51,93,168) on rgb(41,42,51)  2.22:1  x14
     selectors: li.ss-text-danger.d-flex.align-items-center | li.d-flex...ss-text-strong
DARK TEXT rgb(128,129,145) on rgb(41,42,51) 3.71:1  x6
     selectors: span.d-block.text-sm.ss-muted
```

Measured in the browser, rule by rule, rather than reasoned:

| element | the rule that wins | why |
|---|---|---|
| the feature `<li>` | `.plan-card-detail li` — `color: var(--theme-color)` | **(0,1,1) beats a single class (0,1,0).** No `!important` needed |
| the figure label | `.plan_card .card.price-card .card-body span.text-sm` — `#808191 !important` | **(0,4,1) AND `!important`**, so nothing without `!important` can win |
| the figure `<span class="h5">` | `.ss-text-strong` **wins** | `.h5` is (0,1,0) with no `!important`, so source order decides and `store-syria-ds.css` loads later |

**The remedy needed no new CSS and no `!important` of ours.** `store-syria-ds.css` already
prescribes it for the heading case — *"Wrap the word in a `<span>` inside the heading"* — and the
same move works here for a different blocking rule: the text goes into a `<span>` the host
selector cannot match, and the tone class goes on that span.

So the markup is:

```blade
<li class="d-flex align-items-center">
    <span class="theme-avtar"><i class="ss-text-danger ti ti-circle-plus"></i></span>
    <span class="ss-text-danger">{{ __('Custom Domain') }}</span>
</li>

<span class="d-block text-sm"><span class="ss-muted">{{ __('Products') }}</span></span>
```

`PlanScreenLegibilityTest::test_premise_two_host_rules_outrank_a_tone_class_on_the_element_itself`
pins both blocking rules, and
`test_every_feature_row_carries_its_tone_on_a_span_and_not_on_the_list_item` **fails if the class
goes back on the `<li>`** — because an inert class reads as a finished repair.

## 10. The six repairs, each reusing a class the design system already owns

No new CSS was written in this slice. `store-syria-ds.css` is unchanged.

| # | what | findings | measured before | measured after |
|---|---|---|---|---|
| 1 | `.text-danger` → `.ss-text-danger` on 22 elements across three views | **56** | `rgb(255,0,0)`: 4.00:1 light, 3.56:1 dark — **fails in BOTH** | `--ss-danger-fg`: `rgb(140,29,23)` light, `rgb(243,169,164)` dark |
| 2 | the plan card's 8 figure spans → `.ss-text-strong` | **12** (with #3) | `rgb(128,129,145)` 3.71:1 dark | `rgb(232,234,237)` light-theme `rgb(26,29,35)` |
| 3 | its 3 labels → an inner `.ss-muted` span | — | `rgb(128,129,145)` 3.71:1 dark | `rgb(167,171,178)` / `rgb(91,95,102)` |
| 4 | the 7 included feature rows → an inner `.ss-text-strong` span | **2** | inherited `rgb(51,93,168)` 2.22:1 dark | `--ss-fg` |
| 5 | the storage unit suffix → `.ss-input-group__suffix` (2 views) | **4** | `rgb(41,50,64)` on `rgb(41,42,51)` = **1.10:1** | `--ss-fg-muted` on `--ss-surface-sunken` |
| 6 | the plan card Edit → `.ss-btn--ghost` | **2** | the `<i>` painted **white on `rgb(232,248,255)` = 1.09:1** against a 3:1 floor | `rgb(167,171,178)` / `rgb(91,95,102)` |
| 7 | `plans/edit`'s Update + AI button (slice 1 escapees) | **2** | 2.58:1 | 7.92:1 / secondary |
| 8 | `/countries`' three grids → `.ss-dt-card-body` | **12** | delete 2.66/1.30, reset 1.73/1.15, reload 1.74/1.16 | tools `rgb(71,80,105)` / `rgb(198,204,219)`; delete `rgb(180,35,24)` / `rgb(255,155,147)` |

**The AI button goes to `.ss-btn--secondary`, not `--primary`**, following
`category/create.blade.php:54` and slice 1: the form's real primary action is its submit.

**The included-feature ICONS are deliberately untouched, and that is measured rather than assumed.**
`.text-primary` computes `rgb(120,148,198)` on the dark card = **4.65:1**, which passes both the
3:1 non-text floor and 4.5:1. `test_premise_the_included_feature_icon_passes_and_is_therefore_not_touched`
asserts the negative result so it cannot quietly become a repair somebody takes credit for.

### 10.1 How the `/countries` inline style was resolved — the whole risk of repair 8

`country/index.blade.php` carries **92 lines of its own `<style>` in two direction-specific
blocks**. It was measured selector by selector rather than read for impressions:

- It declares **nine** selectors. Compared against `.ss-dt-card-body`'s **49** by **rule subject**
  — the last compound, i.e. the element each rule actually styles — exactly **one** overlaps:
  `.ecom-data-table div.dt-buttons`.
- That rule declares exactly **one property, `width: 100%`**, and it is **inside
  `@media only screen and (max-width: 767px)`**. `.ss-dt-card-body .dt-buttons` declares border,
  border-radius, padding, gap, display and align-items — and **no width**. So the two rules do not
  compete for any property at all, and above 767px the inline rule does not apply.
- **Measured at 1440px:** the tool group is a compact `162×46` segmented control with the DS's 1px
  border, `display: flex`, in both directions. **Measured at 390px:** `320×46`, full content width,
  **page overflow 0 and no viewport overflow**, in dark-ltr and light-rtl.

**Nothing was removed from the inline style and nothing was out-specificity'd from the design
system.** `.ecom-data-table div.dt-buttons` is (0,2,1); beating it would mean naming a vendor class
inside `store-syria-ds.css`, for a phone-width cosmetic that is not a contrast failure.

**My first measurement of this collision was wrong in the safe direction and is worth recording.**
Intersecting every class token of both selector sets reported a second collision,
`.card .card-header .state-set` against
`.card:not(.table-card) .ss-dt-card-body table.dataTable > tbody > tr > td`, because both mention
`.card`. One styles a card header and the other a table cell: sharing an **ancestor** cannot make
two rules fight. `test_the_country_views_inline_style_still_collides_on_nothing` now compares
subjects, and is a **forward** ratchet — it passes before and after this slice, and stops being
true if either side is edited.

**All three tabs are wrapped, not just the open one.** A hidden tab is not measured, so wrapping
only the country tab would have left the state and city tools untouched and the run would still
have read clean.

### 10.2 One consequence of reuse, recorded rather than fixed

Inside `.ss-dt-card-body` the tool **glyphs** stay `rgb(255,255,255)` while the button's own ink
becomes the DS token; they pass because the FILL changed (white on `rgb(58,35,33)` and on the dark
card). It is a small inconsistency that `/countries` now shares with **every merchant grid using
this block**, so changing it is a change to all of them and not this slice's.

## 11. What slice 2 did NOT fix

| n | finding | why not |
|---|---|---|
| **4** | `span.dash-mtext`, the sidebar's active item, at 2.58:1 dark on `/plan` and `/countries` | **`D-25`**, excluded by instruction: `layouts/app.blade.php`, `partision/menu-tree.blade.php` and `partision/menu-zones.blade.php` reach every merchant screen and all 70 modules (**corrected 2026-11-26** — `partision/sidebar.blade.php`, named here before, carries `dash-mtext` zero times) |

The slice-1 exclusions stand unchanged: the other 18 `D-25` findings on the remaining surfaces, the
4 in `packages/workdo/LynomiaChat`, and the 2 needing the Phase 2.5 white-dialog decision re-read.
The two `plans/index` "Expired" notices are still left alone — moving them to `.ss-badge--danger`
is a semantic change to a merchant-visible screen.

**Found while measuring, NOT fixed, and not a contrast finding:**

- **`plans/index` distinguishes an included feature from an excluded one BY COLOUR ALONE.** Both
  states print the same label and the same `ti-circle-plus` glyph; only the tone differs. That is
  WCAG 2.1 **1.4.1 Use of Colour**, and this slice makes both tones legible without making them
  distinguishable without colour. The fix is a different glyph on the excluded branch
  (`ti-circle-minus`), which is a visual decision on a merchant-visible screen rather than a
  contrast repair.
- **`-1MB Storage`** renders literally on a plan whose `storage_limit` is `-1`, where every other
  unlimited value prints "Unlimited". A data-presentation defect in `plans/index`, not a legibility
  one.
- `plans/stripe.blade.php` (13 `.text-danger`), `plans/payment_status.blade.php` (1),
  `plans/request.blade.php` and `plans/cybersourcerequest.blade.php` (`.input-group-text`) carry the
  same patterns and are **out of scope**: they are payment-gateway surfaces, none is a measured
  operator surface, and financial configuration is a standing escalation.

## 12. Slice 2 evidence

| | |
|---|---|
| source census + arithmetic | `tests/Unit/Ui/PlanScreenLegibilityTest.php` — **22 tests, 164 assertions** (14 premises passing before the change, 7 ratchets failing) |
| slice 1's ratchet, widened | `tests/Unit/Ui/SuperAdminPremiumSurfaceTest.php` — `plans/edit.blade.php` added to `OPERATOR_VIEWS`; 14 tests |
| before / after logs and 32 captures | `evidence/gap-179-superadmin-ux-slice-2/` |

**Failing first:** 14 premises pass, 7 ratchets fail on the unchanged tree.

**Reverted, 10 mutations, ALL CAUGHT** — including the inert-class trap (the tone put back on the
`<li>`) and `plans/edit`'s Update button through slice 1's own ratchet.

**THREE of the ten SURVIVED on the first run and each one improved the test.** This is the step
earning its keep for the second slice running:

1. *"the label takes `.ss-muted` on the `.text-sm` span itself"* survived, because the assertion
   looked for the repaired shape **somewhere** in the file and the other two labels still matched.
2. *"`plans/edit` loses the danger tone entirely"* survived for the same reason — three of four
   notes remained and `assertStringContainsString` was satisfied.
3. Two more could not be applied at all (anchor counts 4 and 8), which the harness refuses rather
   than scoring, because a `str.replace` that matches eight places proves nothing about one.

Both weaknesses are the census trap in its per-element form: *an assertion over a file answers a
question about the file, not about every element in it.* Every such assertion is now an exact
**count** — 14 / 4 / 4 danger elements, 8 figures, 3 labels, 7 and 7 feature spans — and a single
reverted element fails it.

**Live revert:** the five views reverted by scripted transform reproduce **exactly 94 findings in
the same 14 groups** with the same per-surface distribution, then restore to 4.

**Suites:** `tests/Unit/Ui` **1,597 pass** (11,294 assertions) · `tests/Feature/Saas` +
`tests/Feature/Platform` + `tests/Unit/Localisation` + `PublicAssetPathDoublingTest` **447 pass** ·
the nine `Feature/Security` and `Feature/Tenancy` files that reference the plan or country views
**188 pass** (2,228 assertions) · `ArabicUiCoverageTest` **3 pass**. All three country TABS were
driven and measured, not only the one that opens: in scope, identical 162x46 tool groups, worst
tool ratio **7.18:1 dark and 6.05:1 light**, up from 1.15-2.66:1.

The whole `Feature/Security` directory was started and **stopped unfinished** rather than reported:
it buffers its output and had produced none at the point it was cut, so there is no result to
quote. The nine files above are the ones that reference the views this slice changed.

## 13. Bilingual — no new strings

**This slice adds no new user-facing string.** Every label it touched was already `__()`-wrapped;
the changes are class attributes plus an `aria-label` and an `aria-hidden` on the Edit control,
both reusing the existing `__('Edit')`. `ArabicUiCoverageTest` passes unchanged and
`ArabicUiCoverageTest::SURFACES` needs no widening — no view directory was added.

Read back in Arabic at the repaired tones: "نطاق مخصص" and "النطاق الفرعي" at `rgb(140,29,23)`,
"غير محدود" at `rgb(26,29,35)`, "المنتجات" and "مخزن" at `rgb(91,95,102)`, the Edit control named
"تحرير". The `/countries` grid was checked for horizontal overflow in RTL at 1440px and 390px: none.

---

# Slice 3 — the platform coupon screens, and two surfaces that were unmeasurable rather than clean

`GAP-179` / `P06-06`. Measured 2026-11-26, after slice 2. §1–§13 above are slices 1 and 2 and are
unchanged.

> Still engineering evidence only. `GAP-179` is **not** closed by this slice either; §17 names what
> remains, with counts. Nothing here is authorised to merge or release.

## 14. What §4's 98 findings actually stood at before this slice

§4's nine groups summing to 98 were re-measured on the branch as it stands, and most of them are
already closed — by slice 2 and by `5be3602bd`, which took the four `LynomiaChat` findings. The
figure below is **measured, not read off §4**, and `APP_DEBUG` was **off** for every run.

| §4's group | n | state before slice 3 |
|---|---|---|
| shared admin chrome (`span.dash-mtext`, the settings tab rail) | **22** | **OPEN. `D-25`, and deliberately left** — see §17 |
| `.text-danger` on the plan screens | 40 | closed by slice 2 (repair 1, which covers 56 against the widened baseline) |
| the plan card's figures | 12 | closed by slice 2 (repairs 2, 3) |
| `/countries`' grid tools | 12 | closed by slice 2 (repair 8) |
| **vendored `LynomiaChat`** | **4** | **closed 2026-11-26 by `5be3602bd`** — `LynomiaChat` is the one package `CLAUDE.md` permits editing, and the badge and tab were taken there, with the third recorded instance of the inert-class trap |
| `/plan`'s `li.d-flex` | 2 | closed by slice 2 (repair 4) |
| `/plan/create`'s unit suffix | 2 | closed by slice 2 (repair 5) |
| `/plan`'s `btn-info` glyph | 2 | closed by slice 2 (repair 6) |
| `/plan-coupon#create`'s "Generate" | **2** | **OPEN, and this slice takes it** |

So of the 98, **76 were already closed, 22 are `D-25`, and 2 were open** — the only one of §4's own
groups a Phase 06 slice may still take being the pair slice 1 left "needing the Phase 2.5
white-dialog decision re-read rather than assumed". **§15 then found 22 findings that §4 never
counted at all**, so this slice closed 24, not 2.

**It is re-read, it exists, and it prescribes the repair.** `P2.5-A-01/A-02`, recorded in
`docs/development/phase-2.5/ACCOUNT-HANDOFF.md` and at `store-syria-ds.css:3611` / `:5786`: the
host keeps `--bs-modal-bg: #ffffff` even in dark mode, so the dialog is deliberately a white sheet
and the design system repaired the **ink** on it, not the surface. Its stated consequence is a
rule, not a judgement call — *"Any design-system component placed inside a modal must carry
`data-ss-theme="light"`"* — and four views already follow it (`users/create`, `category/create`,
`product_brand/create`, `finance/index`). Nothing was awaiting an owner.

## 15. TWO SURFACES THAT WERE UNMEASURABLE, AND THAT IS NOT THE SAME AS CLEAN

Re-measuring found that **§4's 98 was never the whole inventory**, for the third time in this
phase, and both new surfaces were found by ADDING THEM rather than by looking harder:

| surface | why it was not on the list | what it was carrying |
|---|---|---|
| `/plan-coupon/{id}/edit` | Tier C is opened by clicking a `data-ajax-popup` trigger on the parent screen. The edit trigger lives in `plan-coupon/action.blade.php`, which renders only once a coupon ROW exists — and `seed-p2dev.php` created **none**. So the grid was empty, no trigger existed anywhere, and the dialog could not be opened at all | `input.btn.btn-badge.btn-primary` "Update" at **2.58:1 dark** — THE defect slice 1 existed to close — plus the same `btn-outline-primary` "Generate" at **3.07:1 dark** as its create twin |
| `/plan-coupon/{id}` | a `PlatformOperatorOnly` GET that renders a page, so it belonged on Tier A from slice 1. Same missing row: the route does not resolve without one | the DataTables tool buttons at **2.66 / 1.73 / 1.74:1 light** and **1.39 / 1.30 / 1.15 / 1.16:1 dark** against WCAG 2.1 1.4.11's 3:1 non-text floor — **plus 2 more that needed a SECOND fixture row**: with `plan_user_coupons` empty the grid had no data cell, so the order-reference column's `btn-primary` div measured as nothing (§16.3) |

**A MISSING FIXTURE ROW AND A MISSING SURFACE-LIST ENTRY HIDE A DEFECT IDENTICALLY, and neither
shows up as a failure.** Slice 2 recorded the list-entry half (`plans/edit.blade.php`). This is the
fixture half, and it is worse, because adding the surface alone would have produced an
`unreachable` line rather than a finding. `seed-p2dev.php` now seeds one invented coupon.

### 15.1 `/plan-coupon/{id}` was the ONE view in the repository that hand-rolled a DataTable

Censused over every Blade file: **66 views render `<x-datatable>`, and exactly one did not.**
`plan-coupon/show.blade.php` wrote its own `card` / `card-body table-border-style` /
`table-responsive` wrapper and called `$dataTable->table()` directly.

That one difference is the whole defect. The component carries `ss-dt-card-body`, and **every**
repair in `store-syria-ds.css`'s grid-tool block is scoped under that class on purpose — an
unscoped table rule reaches all 70 vendored modules, which `DesignSystemStylesheetScopeTest`
refused in P2.5-DESIGN-K. So the one grid outside the component was the one grid still painted by
the host's raw `btn-light-*` tints: the identical three light ratios slice 2 measured on
`/countries` before reusing the same class there.

The component's own docblock says "the two tables that build their own markup"; measured now there
is **one**, and the figure has drifted. Corrected here, and a census test now asserts the set in
both directions so it cannot drift again silently.

## 16. The baseline and the result

```
surfaces                   27  (slice 2's 25, plus /plan-coupon/1 and /plan-coupon#edit)
combinations               4 (light-en, dark-en, light-ar, dark-ar)
measured (surface x combo) 108 of 108
premise failures           0
unreachable                0
APP_DEBUG                  false   (plus DEBUGBAR_ENABLED=false; grep -c phpdebugbar on a served page = 0)

BEFORE   46 findings in 10 groups
AFTER    22 findings in  1 group    (the shared chrome only — D-25, excluded)
```

| surface | before (t/c/i, light-en · dark-en · light-ar · dark-ar) | after |
|---|---|---|
| `/plan-coupon/1` | 0/0/**3** · **1**/0/**5** · 0/0/**3** · **1**/0/**5** | **0/0/0 in all four** |
| `/plan-coupon#create` | 0/0/0 · 0/**1**/0 · 0/0/0 · 0/**1**/0 | **0/0/0 in all four** |
| `/plan-coupon#edit` | 0/0/0 · 0/**2**/0 · 0/0/0 · 0/**2**/0 | **0/0/0 in all four** |

**24 of 24 addressable findings closed**, and the drop is exactly 24 with **no other row moving** —
every surface that read 0 still reads 0, and each of the eleven `D-25` surfaces still reads exactly
1 per dark combination. `store-syria-ds.css` is **unchanged by this slice**; all four repairs are
reuse of classes it already owns.

### 16.1 ONE OF MY OWN FINDINGS WAS HIDING INSIDE THE `D-25` GROUP, and the census said so

The census keys a group on theme + kind + foreground + background, so the **24**-finding
`rgb(4,34,42) on rgb(51,93,168)` group in the before log is **not** 24 `D-25` findings. Its selector
list gives it away:

```
DARK TEXT rgb(4,34,42) on rgb(51,93,168) 2.58:1 x24 on 12 surfaces
     selectors: span.dash-mtext | span.btn-inner--text | a.list-group-item…active
     e.g.: "Coupons" "#P2DEV-ORD-1" "Lynomia Chat Integration" "Dashboard"
```

**22 are `D-25`'s two chrome selectors and 2 are `span.btn-inner--text` on `/plan-coupon/1`** — the
order reference, which `PlanCouponDetailDataTable` built as a `btn-primary` div. Same colour pair,
same ratio, entirely different owner. Reading the group total as the exclusion's size would have
over-stated `D-25` by 2 and left a finding that is mine unfixed. After the repair the group is 22 on
11 surfaces and `span.btn-inner--text` is gone from its selector list, which is the check that it
really was a different element rather than the same one re-labelled.

### 16.1 The three repairs

| # | what | findings | measured before | measured after |
|---|---|---|---|---|
| 1 | `plan-coupon/show.blade.php` gains `ss-dt-card-body` on the card body it already had | **16** | bulk-delete 2.66 / 1.30, reset 1.73 / 1.15, reload 1.74 / 1.16, colvis+density — / 1.39 | 5 of 5 icons pass in all four combinations |
| 2 | `PlanCouponDetailDataTable`'s order-reference cell becomes a `.ss-code` identifier | **2** | `rgb(4,34,42)` on `rgb(51,93,168)` = 2.58:1 | `--ss-fg` #1a1d23 on `--ss-surface-sunken` #eeeff1 |
| 3 | both coupon dialogs take `data-ss-theme="light"`, and "Generate" becomes `.ss-btn--secondary` | **4** | `rgb(120,148,198)` on the dialog's white sheet = 3.07:1 | `--ss-fg` #1a1d23 on `--ss-surface` #ffffff |
| 4 | `plan-coupon/edit`'s "Update" becomes `.ss-btn--primary` | **2** | `rgb(4,34,42)` on `rgb(51,93,168)` = 2.58:1 | `--ss-on-brand` #ffffff on `--ss-blue-600` #335da8 |

### 16.2 THE FINDING THAT MATTERS MOST: THE OBVIOUS REPAIR WAS WRITTEN, MEASURED CLEAN, AND WITHDRAWN

Repair 1 was first done the tidy way — render `<x-datatable>` like the other 66 views. It measured
**0 findings in all four combinations** and would have been reported as finished. It is **not** the
change that shipped, and no contrast harness could have told me why.

The component also pushes `bulk-delete::pages.script`, which is where `bulkDelete()` is **defined**.
A capability probe on the live screen, with a `plan_user_coupons` row present so the grid is not
empty:

| | `.select-row` | `a.bulk-delete` | `typeof window.bulkDelete` |
|---|---|---|---|
| committed (hand-rolled) | 1 | 1 | **`"undefined"`** |
| converted to the component | 1 | 1 | **`"function"`** |

`buildDataTable()` renders the Bulk Delete button and `buildDataTableColumn()` renders the row
checkbox for **every** grid, so the destructive control is on screen either way — but on this
screen its handler has never existed, so clicking it throws a `ReferenceError` and deletes nothing.
**The conversion would have switched on bulk deletion of coupon-redemption history as a side effect
of a colour change.** That is a business-rule change on an operator screen and a standing
escalation, not a contrast repair.

So the class is added where it was missing instead: one attribute, the same 16 findings, **zero**
behaviour change. `PlanCouponScreenLegibilityTest` now *forbids* the conversion and pins the
component's `@include` as the premise, because the tidier version is exactly what a later reader
would do as a cleanup.

**The first probe of this could not see it**, and that is worth recording too: with
`plan_user_coupons` empty the grid had no data row, `.select-row` read **0** on both sides, and the
reading said the button was harmless. An empty grid hides a capability question exactly as it hides
a cell defect. Both halves of the fixture are seeded now.

### 16.3 And the empty grid was hiding a finding, one level below a surface

With no redemption row, `/plan-coupon/1`'s "Order ID" column rendered no cell at all — so
`PlanCouponDetailDataTable`'s `'<div class="btn btn-primary btn-sm text-sm">…'`, built as a raw
HTML string **in PHP**, measured as nothing. With one row it measures `span.btn-inner--text` at
**2.58:1 dark**: the host's primary fill, the single defect slice 1 existed to close, in a place no
Blade census can see — `GAP-296` censused 1,286 Blade files for exactly this class and a DataTable
closure is outside its population.

It was never a button: no handler, no `href`, no `role`. `.ss-code` is the reuse (slice 1 added it
for `/platform/resources`' storage paths), and its `unicode-bidi: isolate` additionally stops an
ASCII order reference reordering inside the Arabic page — a correctness gain the fill never had.
`e()` is kept and pinned, because `order_id` is in `rawColumns` and a repair that dropped it would
have traded a contrast finding for a stored-text sink.

## 17. What slice 3 did NOT fix

| n | finding | why not |
|---|---|---|
| **22** | `span.dash-mtext` (the active sidebar item) and `a.list-group-item…active` (the settings tab rail), **2.58:1 dark**, rgb(4,34,42) on rgb(51,93,168), on 11 surfaces | **`D-25`, an owner scope decision a Phase 06 slice must not take.** The fix changes chrome **every merchant** sees, not the operator's: the three files that carry `dash-mtext` are `layouts/app.blade.php`, `partision/menu-tree.blade.php` and `partision/menu-zones.blade.php`, and they render on every admin screen across all 70 vendored modules. Re-measured here as exactly 22, unchanged from slice 1 |

**Measured and recorded rather than fixed, outside the 22:**

- **`country/tab.blade.php` carries the unrepaired copy of `/countries`' grid, and its route has
  NO CALLER.** It has `card-body table-border-style` without `ss-dt-card-body` and a
  `btn btn-sm btn-primary` "Create Country" — the exact markup slice 2 repaired in
  `country/index.blade.php`, in the partial that would REPLACE those tabs after a create or
  delete. Searched over every `.php`, `.js` and `.blade.php` outside `vendor/`: the only hits for
  its route are the declaration (the route named `country.tab`) and `CountryController::getAllCountry`'s
  own `view()` call. **Nothing calls it**, so it paints on no screen an operator can
  reach and its findings are not in the product. It is the one entry in
  `PlanCouponScreenLegibilityTest::DECLARED_HAND_ROLLED`, declared with that measured reason rather
  than repaired, because a change with no measurable effect cannot be verified differentially and
  an unverifiable change reads as a finished repair — §10.2's finding, applied to a whole file. **If that route is
  ever wired up, this is a live 12-finding regression.**
  **TWO CORRECTIONS AND AN INSTRUMENT, 2026-12-13.** *"UNROUTED"* was false as written — the route
  is DECLARED (`Route::post('/country-tab', …)->name('country.tab')`) and simply has no caller, and
  a reader who checks the first claim finds a route and concludes the whole paragraph is wrong. The
  citation `routes/web.php:531` was **stale**: the declaration is at **584**, so this paragraph now
  names the route and the handler, neither of which drifts. **And the premise was asserted by
  nothing** — the only thing checked was that the word *unrouted* appeared in the exemption's
  reason string, so the day a caller is wired this becomes the live regression the last sentence
  promises while the suite stays green.
  `PlanCouponScreenLegibilityTest::test_premise_nothing_in_this_repository_calls_the_route_the_exemption_rests_on`
  now measures it, as a SAFE-SET census (every occurrence of the token must match a declared
  NON-caller, since a list of the spellings a caller might use is always short by one): **18
  occurrences, 0 callers**. `tests/Support/bin/mutate-gap179-slice3.py` — which had been registered
  in no liveness gate, and whose mutation 4 anchored on the exemption reason string these
  corrections rewrote, so it matched ZERO times and printed *"survived"* — is re-pointed, extended
  to **14 mutations, all caught**, and registered in `UiMutationRostersAreLiveTest`.
- **`plan-coupon/show.blade.php` calls the jsPDF constructor on page load.** Left in place by this
  slice as a behaviour change outside a contrast slice. **CORRECTED AND REPAIRED 2026-12-06 — the
  conclusion here was right and BOTH of its reasons were wrong, one of them in the dangerous
  direction.**

  This paragraph said *"jsPDF is loaded by nothing"*, having looked for a bundle under
  `public/vendor/`. Measured: `public/js/jspdf.umd.min.js` **is** shipped,
  `resources/views/partision/footerlink.blade.php` loads it, and `layouts/app.blade.php` includes
  that partial — so **the library is on every admin page.** What actually stopped the block is the
  UMD build's namespace: the bundle attaches `jsPDF` to a `window.jspdf` object and creates no bare
  global. The only thing between an operator and a PDF window on every page view was the spelling
  of one identifier, and `window.jsPDF = window.jspdf.jsPDF` is a one-line shim people paste
  without thinking. *"Loaded by nothing"* invites someone to add the library; *"the global is
  namespaced"* warns them.

  The second reason — *"if it ever resolved it would pop a PDF in a new window"* — is also wrong.
  `fromHTML` was removed in jsPDF 2.x and is **absent from the shipped bundle** (measured), so a
  shim would have produced a different thrown error rather than a PDF. The block could not work in
  any configuration reachable from this repository, which is exactly why deleting it was **not** a
  behaviour change.

  **And there was a second site this section never named: the identical block on
  `resources/views/coupon/show.blade.php`, a MERCHANT screen.** Found by censusing the constructor
  across all 683 first-party Blade views rather than re-reading the one site already written down —
  one site named in a document is never evidence about the population. Both are removed, each
  leaving a comment that records why, and the census now asserts the population (nobody calls that
  constructor) plus all three premises above, in both directions:
  `tests/Unit/Ui/CouponPdfLandmineCensusTest` (6 cases) and
  `tests/Support/bin/mutate-p06-06-coupon-pdf.py` (**7 of 7 caught**, the shim among them). Neither
  screen is driven by any Feature test, so the census compiles both views through the application's
  own Blade compiler and runs `php -l` on the output.
- **The admin chrome reaches off-origin on every page.** With off-origin requests aborted the run
  reports **366–367** per full pass: `cdnjs.cloudflare.com` ×56, `unpkg.com` ×28,
  `ecom-demo.workdo.io` ×6 and `workdo.io` ×1–2 per combination. Not a contrast finding, and it
  moved **no** count (§18), but it means the operator admin is not self-contained.

## 18. Slice 3 evidence

| | |
|---|---|
| source census + arithmetic | `tests/Unit/Ui/PlanCouponScreenLegibilityTest.php` — **11 tests, 97 assertions** (4 passing before the change — 2 premises, the arithmetic, and the one forbidding the withdrawn repair — and **7 ratchets failing**) |
| the mutation list | `tests/Support/bin/mutate-gap179-slice3.py` — **12 mutations, ALL CAUGHT**, at least one per repaired group |
| the instrument | `tests/Support/bin/measure-superadmin-premium-live.cjs`, with two surfaces added, `.phpdebugbar` excluded by ancestor, and off-origin requests aborted |
| the fixture | `database/seed-p2dev.php` — one invented plan coupon and one redemption row, without which two surfaces cannot be reached and a third renders no cell |
| before / after logs and 24 captures (all 12 pairs differ by hash) | `evidence/gap-179-superadmin-ux-slice-3/` |

**Failing first:** on the unchanged tree, **4 pass and 7 ratchets fail**. The premises passing first is
what makes the ratchets worth anything.

**ONE MUTATION SURVIVED FIRST TIME AND IT IMPROVED THE TEST,** which is the step earning its keep
for the third slice running. Mutation 4 added a constant the test never reads, so it changed nothing
and proved nothing — `mutate.py` guards that the anchor MATCHED, not that it mattered. Rewriting it
to add a bogus entry to the declared list exposed a real weakness: emptying
`HAND_ROLLED_AND_REACHABLE` made the repair assertion a no-op while the set comparison still
passed, so the whole check could be switched off in one line. The two lists are now tied together
by a rule with no third option, and mutation 4b attacks it directly.

**Live revert:** the four files restored with `git stash` reproduce **exactly 24 findings in
10 groups** on the three surfaces with the same per-surface distribution, then return to **0 in 0 groups**.
`php artisan view:clear` between every transform, because Blade recompiles only when the source is
newer than the compiled file.

### 18.1 THE INSTRUMENT WAS CHANGED, SO IT WAS PROVED TO BE A NO-OP — and then proved to bite

A changed instrument can account for a fall in a total, so both changes were made **before** the
baseline and measured in both directions.

- **No-op on the numbers.** The unmodified harness over slice 2's 25 surfaces reports **24 findings
  in 2 groups**; the modified harness over the same 25 reports **24 in 2 groups**, with
  byte-identical per-surface tables. The 20 extra findings in the 27-surface log are the two new
  surfaces, not the instrument.
- **AND THE `.phpdebugbar` EXCLUSION IS NOT INERT, which a no-op alone cannot show.** Measured with
  `APP_DEBUG=true` and `DEBUGBAR_ENABLED=true`, on `/plan-coupon/1`: with the exclusion removed the
  harness reports **3 findings per theme** on `span.phpdebugbar-badge.phpdebugbar-visible` at
  exactly **3.89:1**, rgb(255,255,255) on rgb(235,68,50); with it restored, **0**. Both directions,
  one surface, same minute. **`CLAUDE.md` §6 says "four findings per theme"; on this surface it is
  three** — the count is however many badges the bar happens to show, so the figure is not a
  constant and the right control is the setting, not a number.
- **The premise assertion still bites.** `--skip-state` on these three surfaces: **3 premise
  failures, 0 contrast findings, 0 of 3 measured** — nothing measured, which is the only honest
  outcome for a run that claims a combination it did not write.

**Suites:** `--testsuite=Unit` **6,771 passed, 1 skipped** (60,612 assertions) · `tests/Feature/Platform`
plus the plan-coupon, operator-principal and subscription security files **343 passed** (1,308
assertions) · `tests/Unit/Merchant/ArabicUiCoverageTest` + `tests/Unit/Localisation` **58 passed**
(740 assertions).

## 19. Bilingual — no new strings

**This slice adds no new user-facing string.** Every label it touched was already `__()`-wrapped;
the changes are a `data-ss-theme` wrapper, class attributes, and `aria-hidden="true"` on the two
decorative `ti-history` glyphs inside the Generate controls. `ArabicUiCoverageTest` and
`tests/Unit/Localisation` pass unchanged, and `ArabicUiCoverageTest::SURFACES` needs no widening —
no view directory was added.

All four combinations were measured for all three surfaces, 0 premise failures, and the Arabic
labels read back at the repaired tones: "توليد" (Generate) and "تحديث" (Update) on the white dialog
sheet, and the grid tools "حذف المجموعة", "إعادة تعيين", "إعادة التحميل", "اختيار الأعمدة" and
"كثافة الصفوف" — every one of which was a finding in Arabic before, and none of which is now. The
12 after-captures all differ by hash, in both directions.

---

# Slice 4 — composition, not contrast: three operator registers recomposed

**2026-12-16, branch `lane/premium-superadmin`.** Addendum C's first clause is *premium
role-appropriate design*. Slices 1–3 all read it as **contrast**, and closed contrast: on
2026-12-16 the unmodified harness measured `/platform/host-claims`, `/platform/security-log` and
`/platform/operations` across four combinations and reported **0 contrast findings in 0 groups**,
`APP_DEBUG=false`. Every one of those screens was, at the same moment, a vertical stack of
equal-weight full-width boxes. **A screen can be perfectly legible and still tell an operator
nothing at a glance**, and nothing in this document had ever measured the second thing.

## 20. The population, measured rather than asserted

**The instruments were reused, not rebuilt** — `tests/Support/bin/measure-superadmin-premium-live.cjs`,
`tests/Support/bin/grant-dev-operator-role.php`, `docs/development/phase-2/tools/set-admin-preview-state.php`.

**The declared operator surface is 47** — `TIER_A` 29 + `TIER_B` 14 + `TIER_C` 4 (modal fragments),
parsed out of the harness rather than retyped. **46 map to a first-party view file**; the 47th,
`/super-admin/lynomia-integration`, is a package view. `tests/Feature/Ui/OperatorContrastSurfaceCensusTest`
(**5 passed / 21 assertions, exit 0**) confirms that set is still every operator-gated page GET in
the booted route table, so the population below is the whole surface and not a sample.

Across those **46 views**, counted on comment-stripped source:

| signal | count |
|---|---|
| `@section('page-title')` | **42** |
| `@section('breadcrumb')` | **41** |
| `@section('action-button')` — an action in the page header | **10** |
| `<x-ss.card>` (the padded component) | 16 |
| `<x-ss.stat>` / `<x-ss.stats>` | 16 |
| raw Bootstrap `.card` | 23 |
| **`@section('page-subtitle')`** | **1** |
| **an `<x-ss.stats>` summary band** | **4** |

Scored 0–4 on composition — summary band, action in the page header, a composed `<x-ss.empty>`
state, and more than one distinct column width — **not one of the 46 scored 4/4**. One scored 3/4
(`/users`); **33 of 46 scored 1 or 0**. Tier A alone: 0 at 4/4, 7 at 2/4, 16 at 1/4, 5 at 0/4.

**THE FIRST SIGNAL I USED WAS THE WRONG ONE AND IT READ AS A CATASTROPHE.** I began by counting
`<x-ss.page-header>` and got **0 of 46**, which would have said no operator screen has a page
header at all. The page header on this product is supplied by the LAYOUT — `layouts/app.blade.php`
fills it from `@section('page-title')`, `@section('page-subtitle')`, `@yield('breadcrumb')` and
`@yield('action-button')` — so the component is the wrong instrument and 42 of 46 do have one. The
real finding was the **subtitle**: one screen in 46.

## 21. A defect the census found, measured in Chromium rather than read off the source

**`.ss-card` CARRIES NO PADDING OF ITS OWN.** `store-syria-ds.css` puts it on `.ss-card__body`,
which `<x-ss.card>` emits and a hand-written `<div class="ss-card">` does not.

**88 hand-written `.ss-card` elements across 34 first-party views.** Probed live as
`operator@example.test` on `/platform/host-claims` and `/platform/security-log`: every one computes
`padding: 0px 0px 0px 0px`, its first child's box inset **1px** — the border — and
`firstMarginTop: 0px`. Each section heading on those pages was printed **across the rule above it**.
Worst files: `superadmin/host_claims.blade.php` (6), `analytics/index.blade.php` (5),
`superadmin/platform_incidents/show.blade.php` (5), then eleven files with 4.

**This slice owns the operator's.** The other 30 files belong to other lanes and are recorded here
rather than ratcheted, because a guard over them would go red on somebody else's merge.

## 22. What was done — depth, not breadth

Three screens, chosen because all three are **registers** — things an operator reads down during an
incident, not dashboards they glance at — so one composition answers all three and the vernacular
is the ruled ledger rather than the tray of cards:

| surface | view |
|---|---|
| `/platform/host-claims` | `resources/views/superadmin/host_claims.blade.php` |
| `/platform/security-log` | `resources/views/superadmin/security_log.blade.php` |
| `/platform/incidents` | `resources/views/superadmin/platform_incidents/index.blade.php` |

Each now reads: **a four-measure band** ruled across the top, every tile carrying an explicit
`period`; then a **split** — the thing a person opens the screen to DO in the main column, beside a
**margin rail** holding the copy that explains the register; then the long tables at **full width**,
captions ruled OUTSIDE the surfaces they introduce.

**NOT ONE SENTENCE WAS DELETED.** The teaching copy was DEMOTED to the rail: on all three screens
it had been the first and widest block on the page, so the first thing an operator saw during an
incident was three paragraphs about what an incident log is.
`OperatorRegisterCompositionTest::test_each_register_screen_puts_its_teaching_copy_in_a_margin_rail`
asserts the sentence is still there, keyed per screen because each heads it in its own words.

**THE TABLES ARE OUTSIDE THE SPLIT, AND THAT IS A MEASUREMENT.** The host-claims trail (6 columns),
the security events table (4) and the incidents tables (6) each clipped at the main column's edge at
1440px with the rail beside them. The first draft had them inside.

**THE SECURITY LOG'S FILTER LOST ITS CARD.** `<x-ss.card>` around `.ss-filterbar` drew a frame
inside a frame — `.ss-filterbar` already carries a border, a radius, a background and padding. That
is why the security log is the one screen of the three that delivers **zero** `.ss-card`, and why
the rendered guard counts cards across the set rather than per screen: a per-screen premise could
only be satisfied by putting the double frame back.

**A DIRECTION BUG THE ARABIC CAPTURE FOUND, AND IT IS WORTH THE PARAGRAPH.** The security log's
rail prints the log channel, which is machine text, and the first draft wrote `dir="ltr"` on the
`<dd>`. `dir` on a BLOCK changes the paragraph direction **and therefore the alignment**: measured
on the rendered Arabic page, the term sat at x=299 (the right edge, correct for RTL) and its value
at x=269–299 only after the fix — before it, the value was flung to the LEFT edge, the width of the
rail away from the label it belongs to. The repair is `<bdi dir="ltr">` **inside** the block: it
orders the characters without touching the block's alignment. The attribute hides that distinction
and a source review cannot see it.

## 23. The layer

**`public/css/store-syria-premium-operator.css`** (new), loaded by
`resources/views/layouts/includes/store-syria-premium-operator.blade.php` **after** the design
system — at equal specificity source order decides. A separate file on purpose: three lanes run in
parallel and `store-syria-ds.css` is where they would collide, and deleting this one touches no
merchant screen.

Three disciplines, each asserted:

- **every selector confined by an `ss-` class** — this sheet loads on a page it shares with the
  vendored WorkDo theme and 70 modules;
- **no literal colour** — every value is an `--ss-*` token, which is re-declared under
  `data-ss-theme="dark"`, so both themes are correct by construction rather than by a measurement
  somebody has to repeat;
- **logical properties only** — `inline-start` / `inline-end` / `block-start` / `block-end`, so the
  Arabic page mirrors by construction. The admin's RTL build is a vendored sheet nobody here may
  edit.

## 24. Evidence

**The harness, unmodified, three surfaces × four combinations, `APP_DEBUG=false` and
`DEBUGBAR_ENABLED=false` (a `.env` written for this worktree; the debug bar is excluded by ancestor
as well, never by subtracting a constant):**

```
measured (surface x combo) 12 of 12
premise failures        0
unreachable             0
contrast findings       0 in 0 groups
PASS   (exit 0)
```

All **12 captures differ by SHA-256**, which is what distinguishes four real combinations from one
screenshot taken four times. Full-page PNGs at `deviceScaleFactor: 2`:
`docs/development/phase-6/evidence/p06-06/`.

**THE CONTRAST RESULT IS THE POINT, NOT A DISAPPOINTMENT.** It read PASS *before* this slice too.
That is the evidence that **composition is a different measurement from contrast**, and that the
first three slices' clean sheets were never evidence about it.

**Tests added:**

- `tests/Unit/Ui/OperatorRegisterCompositionTest` — **9 cases**. Source and stylesheet. Opens with a
  premise case that re-measures `.ss-card`'s lack of padding **in both directions** off the design
  system, because the whole file rests on it: if `.ss-card` ever gains padding the `__body`
  requirement becomes a preference rather than a defect guard, and the test should say so instead of
  passing.
- `tests/Feature/Ui/OperatorRegisterCompositionRendersTest` — **4 cases**. The delivered HTML, as the
  operator, DOM-parsed. Three of its assertions cannot be made against source: every `.ss-card` the
  request produced carries a `.ss-card__body`; the Arabic band labels are **reached** (a key typed
  into `ar.json` and never rendered passes `ArabicUiCoverageTest`); and the **landed path** is
  asserted rather than the status, because a gate in this product refuses with
  `redirect()->route('dashboard')`, which is HTTP 200 on a different screen. It follows redirects by
  hand with a cap and fails on a loop, never `followingRedirects()`, which is unbounded.

**THE REMOVAL CHECK WAS RUN TWICE, NOT ASSUMED** — once on the two-screen draft and again on the
finished three. Both times: the views reverted with `git checkout --`, the new stylesheet and
include deleted, `php artisan view:clear` run (compiled Blades are a third cache and reverse
mutation results — a restore without it renders the PREVIOUS version and the check reads as CAUGHT
when the test never saw the change), then both files re-run.

**Final state, three screens: 11 failed, 2 passed of 13.** The two that passed are both PREMISES
and both correctly unaffected — `premise_a_hand_written_ss_card_really_is_unpadded` is a fact about
`store-syria-ds.css`, which the revert does not touch, and
`every_recomposed_screen_declares_the_sentence_it_must_keep` compares two constants inside the test
file. Every case that makes a claim about the redesign went red. (The two-screen draft read 7 of 8
and 4 of 4 the same way.)

The first Feature failure printed the defect itself off the live page:
`/platform/host-claims: card #0 has no '.ss-card__body' … Markup: <div class="ss-card"><h2 class="h5 mb-1">What this screen is for</h2>`.
Everything was restored and both files re-run: **13 passed, 227 assertions**.

### 24.1 A defect in this slice's own instrument, found by counting what it saw

`OperatorRegisterCompositionTest`'s stylesheet case asserts three disciplines — every selector
confined by an `ss-` class, no literal colour, logical properties only. The first version anchored
its selector census on `(^|\})`: *a selector follows the END of the previous rule*. True at the top
level; **false for the first rule inside a media query**, which follows an OPENING brace.

Measured on the sheet: **24 opening braces, 2 at-rules, 22 rule blocks — and the census read 20.**
The two it could not see are `.ss-op__split` and `.ss-op__rail` inside
`@media (min-width: 64rem)` — i.e. the whole responsive half of the design, exempt from the check
that case exists for, while the case reported green.

Fixed by anchoring on `[{}]`, and — the part worth copying — by adding a **premise that the census
saw every rule block**, so it cannot silently miss one again. Re-measured after the fix: 22 of 22
captured, 0 unconfined, 0 literal colours, 0 physical properties. This is the safe-set lesson one
step in: the colour and direction checks already ran over the whole file and were never affected;
only the check that had to RECOGNISE something was blind, and recognition is where a census fails.

### 24.2 Four existing ratchets fired on this slice, and all four were real

None was relaxed; each was extended with a dated note and a re-measurement.

| ratchet | what moved |
|---|---|
| `EvidenceRecordsAcrossPhasesTest` | the new evidence directory had captures and no machine-readable record. `measurements.json` is now written in the same run as the captures, and its 12 recorded SHA-256 prefixes were verified against the 12 committed PNGs |
| `StaffCardAccessibleNamesTest` / `HeaderDropdownTriggerNamesTest` | 37 keys went into `ar.json` without `en.json`. `TranslationFileIntegrityTest` pins the orphan count at **0** (the 31 those two messages name is stale); all 37 added to `en.json`, orphans back to 0 |
| `StatHintIsVisibleTest` | the `x-ss.stat` hint count 36 → **48** across 14 → **17** files, re-measured rather than summed (36 + 12 = 48, 14 + 3 = 17 agree). Twelve new tiles, four per screen, every one a COUNT with a definition rather than a caveat |
| `UnescapedOutputCensusTest` | `bladeFiles` 1,464 → **1,465**, the one new include. `scannableFiles` HELD at 509, `sites` at 2,385, `unsafe` at 397 — read, not inferred. The same figure updated in `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md`, which the test asserts in both places |

And a fifth, `CitedTestMethodsExistTest`, caught a consequence rather than a count: renaming
`StatHintIsVisibleTest::..._across_ten_files` (it had carried a stale figure in its own name since
before the file count was eleven) broke a Phase-5 evidence README that cited it. Repointed, with a
note in `cited-test-method-corpus-triage-2026-12-02.md` — whose own entry had recorded that method
as having *"deliberately stopped carrying the count"* while the replacement name still carried one.

### 24.3 Suites

Run in this worktree only, one `php artisan test` process at a time, nothing merging in:

| suite | result |
|---|---|
| `tests/Unit/Ui` | **2,699 passed** / 32,615 assertions, exit 0 |
| `tests/Unit/Governance` | **204 passed** / 2,373 assertions, exit 0 |
| `tests/Unit/Security` | **471 passed, 1 skipped** / 48,372 assertions, exit 0 |
| `tests/Unit/Localisation` | **183 passed** / 1,364 assertions, exit 0 |
| `tests/Unit/Merchant` | **46 passed** / 1,268 assertions, exit 0 |
| `tests/Feature/Ui` | **68 passed** / 756 assertions, exit 0 |
| `tests/Feature/Operations` | **126 passed** / 12,330 assertions, exit 0 |
| `tests/Feature/Saas` | **551 passed** / 14,795 assertions, exit 0 |
| `tests/Feature/Security` | **9,267 passed** / 99,931 assertions, exit 0 |

## 25. Bilingual — 37 new strings, and a census that was not watching

**`ArabicUiCoverageTest::SURFACES` did not cover `resources/views/superadmin/`.** Measured before
widening it: that directory holds **463 distinct `__()` keys and 0 were missing** from `ar.json`,
`platform_incidents/` another **59 / 0**, `iam/` **36 / 0**. So the Arabic was in good order — and
**nothing was asserting it**, which is the same shape as every unguarded figure this project has
been bitten by. Two globs were added (`glob()` does not recurse, hence the second), and the slice
immediately owed the new census **27** strings, then **10** more for the incidents register:
**37 added to `resources/lang/ar.json`, purely additive** (8,372 → 8,409 keys; the only deleted line
is the former last entry gaining a comma).

Arabic was then verified on the **rendered** page in all four combinations: the band, the rail and
the section captions read in Arabic, the rail mirrors to the left with its hairline rule on the
right, and machine text (hosts, channels, timestamps, counts) stays left-to-right inside an
isolating run.
