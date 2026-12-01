# Phase 2.5 — the merchant admin, measured in four combinations (2026-12-01)

Three Phase 2.5 traceability rows had a measurement, not a decision, as their remaining limb. This
is what the measurement said. Every figure here comes from a run whose log and machine-readable
record are committed under `evidence/merchant-admin-sweep-2026-12-01/` and
`evidence/frag-unfiltered-2026-12-01/`; nothing in this document is inferred from a slice report.

| row | its remaining limb | what this closes |
|---|---|---|
| `P2.5-F-04` | "produce a control inventory (per surface: controls before, controls after) rather than inferring it from per-slice reviews" | a measurement over 46 shared rendered surfaces + 15 that did not exist before, with every loss named and dispositioned |
| `P2.5-B-02` | "build a per-capture assertion (route/title/landmark text read out of the page at capture time and stored beside the PNG)" | built, and exercised over 244 page captures and 107 fragment captures; the gate passes over both |
| `P2.5-G-03` | "Run the fragment harness unfiltered once and commit the full measurements.json" | run; 27 of 29 surfaces recorded, the other 2 refused with a named reading |

and the cross-phase accessibility obligation — Arabic RTL and English LTR × light and dark — is
measured over **244 of 244 cells with 0 premise failures**, with seven defects found and fixed.

---

## 1. How the run was constrained, and why each constraint is there

Each of these has produced a wrong reading on this project before.

- **`APP_DEBUG` off, and observed rather than assumed.** Every cell asserts `debugbarRoots == 0`
  and fails its premise otherwise. With the bar on, a harness measures `span.phpdebugbar-badge` at
  3.89:1, and the number of phantom findings is however many badges the bar happens to show — four
  on one surface, three on another — so a harness that subtracts a constant is wrong on the next
  surface. `.phpdebugbar` is also excluded **by ancestor**, as a second line of defence.
- **Port 8931, not 8899.** A lane once measured 8899 and got a different worktree's server. The
  shared `serve-dev.sh` now takes `PORT` and prints the document root it is serving.
- **The document root verified before the run.** `/assets/css/style.css` 5602 rules,
  `style-dark.css` 5615, `rtl-style-dark.css` 5610, `/css/store-syria-ds.css` 817, all
  `200 text/css`. With the wrong root every stylesheet returns 200 as `text/html` and parses to
  ZERO rules, and a completely unstyled page reports "0 contrast failures".
- **The compositing text-node walk is the instrument.** Reused in substance from
  `measure-shared-chrome.cjs` ← `measure-superadmin-premium-live.cjs` ←
  `census-low-contrast-text.cjs`, so a number here is the same KIND of number as one there. A quick
  colour probe has twice reported a FAIL here where the real harness read clean.
- **The theme and direction are written server-side.** The admin theme is a setting;
  Playwright's `colorScheme` emulation changes nothing, and `set-admin-preview-state.php` records
  that `users.language = ar` OVERRIDES `SITE_RTL`, so writing the setting alone produced three
  identical RTL renders once.
- **Every surface is DISCOVERED, not hand-picked.** 251 parameterless GET routes probed; 61 kept;
  190 excluded, each with the reading that excluded it (101 redirected, 41 no admin landmark, 16
  not HTML, 11 HTTP 500, 10 HTTP 403, 6 404, 3 navigation errors, 1 landmark with no text, 1 400).
  A screen the principal cannot open answers `redirect()->back()` at HTTP 200, and nine routes were
  once photographed as the dashboard while every row reported "ok".

---

## 2. `P2.5-F-04` — the control inventory

### 2.1 What was compared

The **after** side is this branch, served on 8931. The **before** side is the read-only historical
checkout at `/home/user/wt/prem-before` (`20c3ad1fc`, 2026-11-02), served on 8932 with `--repo`
still pointing at this tree, so the same state tool and the same fixture database drive both sides
and the same harness build measures both.

**The before side yielded 46 cells of a possible 244, and that is a fact about the 2026-11-02 tree.**
Its 198 premise failures are three populations, each named in `before/run.log`:

- every **dark** cell: `data-ss-theme=null`, a light `bodyBg`, `mainStyle=…/style.css` — the
  merchant admin had **no server-side dark theme at all** at that commit;
- every **Arabic** cell: `dir=ltr` — that layout did not derive the direction from the user's
  language;
- 15 surfaces answered 404, 500 or a redirect because they did not exist yet.

The harness refused to measure a cell it had mislabelled rather than reporting a "dark" reading of
a light page. So the before inventory is its `light-en` pass, and the after inventory is the
maximum across its four — stated here rather than left for a reader to work out.

### 2.2 The figures

    surfaces on both sides     46
    surfaces only in before    0
    surfaces only in after     15
    controls before (total)    1802
    controls after  (total)    1881
    surfaces that lost one     7   (CAPABILITY level -- the gate)
    present but never painted  0

The 15 that exist only now: `/analytics`, `/app-setting`, `/customer-segments`, `/deliveryboy`,
`/finance-reports`, `/merchant-announcements`, `/merchant-help`, `/product-list`,
`/recovery-queue`, `/support-access`, `/theme-customize`, `/top-all-reports`, `/verification`,
`/warehouses`, `/warehouses/stock`.

The per-surface table — controls before, controls after, visible before, visible after, lost,
added, for all 46 — is `evidence/merchant-admin-sweep-2026-12-01/control-inventory-per-surface.md`.
Exact counts, every surface. No percentage, and no sample presented as a total.

### 2.3 The comparator had to be built three times, and that is the finding

The exact control key (tag | accessible name | target) is the right MEASUREMENT and the wrong
COMPARATOR. It reported **38 of 46** shared surfaces as having lost a control, and **not one** was
a lost capability. Three reasons it cannot see past, each measured:

1. **An encrypted id differs on every render.** `Crypt::encrypt()` is AES-CBC with a random IV, so
   `/order-view/eyJpdiI6…` never matches between two runs — 32 "lost" order links on `/order-grid`
   and 62 on `/order-kanban`, with the same number "added".
2. **The name was supposed to change.** Phase 2.5 gave controls accessible names on purpose:
   `input:checkbox||field:select-all` became `input:checkbox|Select all rows|field:select-all`.
   Reading the Arabic pass as well means the same control also appears under its Arabic name.
3. **The element type was supposed to change.** `/setting`'s **21** tabs moved from `<a>` to
   `<button>` — the ARIA tab pattern — with identical names and identical targets. The exact key
   called all 21 lost and all 21 added.

So the **gate** is the capability key: the normalised target alone, with an encrypted blob and a
numeric id normalised and the query string dropped. "Can a merchant still reach this from this
screen" is the question `P2.5-F-04` asks. Both other levels are still reported (282 exact-key
differences on 38 surfaces, 39 name-only moves on 14) because a name that moved is worth seeing.

A further correction, measured: the per-surface TOTAL is a per-combination node count, not the
union of keys. The union exists so an RTL-only control is not read as absent, but as a total it
double-counts — `/dashboard` reported 93 controls where every one of its four cells measured 51.

### 2.4 The seven capability-level losses, each dispositioned

| surface | the reading | disposition |
|---|---|---|
| `/order-kanban` | `select field:order_status` 62 → 0, and `select name="delivered"` 0 → 54 with the same option list | **A FIXED DEFECT.** `kanban-card.blade.php` records it: the board's select was named `order_status`, `OrderController::order_status_change()` reads `delivered`, so `$data['order_status']` was null and **every move on the board matched none of the writer's branches**. The capability is not lost, it is restored |
| `/order-kanban` | 62 → 56 cards, and a new `a → /order` reading "See all 56 in the list" | a deliberate cap with a navigation entry point to the rest. A screen reachable only by typing a URI is not delivered; this is the opposite |
| `/customer-grid` | `a → /customer/<id>` 3 → 0 | the control is now inside `@permission('Show Customer')`, and the fixture merchant **does not hold it** — measured in the fixture database (`Show Customer` 0 rows; `Manage Customer` 1). A permission gate, not a silent removal. Present for an authorised merchant |
| `/dashboard` | `a → /order` 12 → 10 | `$ssStatusHref` requires `$n > 0`: a status chip with a count of **zero** no longer links to a filtered list that is empty. The chip, and the number, still render |
| `/dashboard` | `a → /product` 3 → 2 | **A FIXED DEFECT**, recorded in `dashboard.blade.php`: the top-products thumbnail `@if` used to sit INSIDE the anchor, so a product with no cover image rendered an empty 4×4 link — two 2px borders and nothing between them — with no accessible name. One fixture product has no cover image |
| `/dashboard`, `/users` | `a → /storage/uploads/profile/avatar.png` 1 → 0 and 3 → 0 | the href moved to `/images/avatar-placeholder.svg`, and the image gained an `alt` that names the person. The link is there and is now announced |
| `/order-grid` | `a → a` 17 → 1 | anchor-based filters (`href="#"`, no name, no target) replaced by a real filter form: `ss_from`, `ss_to`, `ss_status`, `ss_payment`, `ss_source`, `ss_return`, `ss_apply` and a disclosure checkbox |
| `/order/create` | `input:text → text` 1 → 0 | this lane's own change: the subtotal field gained `id="ss-order-subtotal-0"`, so its key moved from `text` to `field:…`. It is the fix, read back |

**No merchant capability was lost to a visual change.** Two of the seven are defects that the
inventory surfaced — a board whose status writes were a no-op, and an empty unnamed link — and one
is a permission gate the before tree did not have.

---

## 3. `P2.5-B-02` — the per-capture assertion

The row's alternative was "accept the residual risk explicitly". It is built instead.

Each capture's sidecar is written in the same step as the PNG, so a capture and its assertion
cannot come apart, and it records what the page said about itself: the landed route, the HTTP
status, the title, the `h1`, the landmark selector, **both** text lengths, the first 140 characters
of the content, the theme/direction/language the document reported, the body background, the
stylesheet that painted it, and the `.phpdebugbar` root count.

    page captures      244 PNGs, 244 sidecars, 244 judged, 0 findings   PASS
    fragment captures  107 PNGs, 107 sidecars, 107 judged, 0 findings   PASS

Two lengths, not one, is the measured part: the empty variant panel once held **17,186 characters
of `textContent` against an `innerText` of ZERO** (its children were META, SCRIPT, TEMPLATE,
SCRIPT, SCRIPT), so a content check over `textContent` calls a screen that displays nothing
populated.

**This is what would have caught the `<x-*-layout>` failure**, and the sidecars prove it on a real
surface. `deliveryboy__dark-ar.png.assert.json` reads
`contentInnerTextLen: 85`, `contentHead: "لا يوجد مندوبو توصيل بعد …"` — where the same surface
measured `contentInnerTextLen: 0` on 2026-11-30, at HTTP 200, with the right title and the right
breadcrumb.

### 3.1 The comparator was wrong twice about fragments, and both times it was right to complain

Wiring sidecars into `shoot-fragments.cjs` exposed two page-shaped assumptions. Each fix is gated
on a key only a fragment carries, so **no page sidecar changes meaning**, and each has both
directions driven in `CaptureAssertionVerdictTest` (15 tests before, 21 now).

1. **A fragment's `surface` is a SLUG.** All 106 captures read
   `wrong-route: claims x-datatable, the page was at /product`. A fragment now names its host route
   separately; `claimed.route` wins when present.
2. **A fragment may legitimately have no text**, and the harness already knew why — its own arrival
   test reads "a status cell is a switch and a badge, so counting its characters measures nothing
   about whether it rendered". `customer-status-toggle` and `customer-status-toggle-off` capture at
   zero characters in all four combinations, correctly, and the page-shaped `empty-content` rule
   refused all eight. A sidecar carrying a `visibleControls` reading now gets the same widening:
   text OR a visible control. NEITHER still fails. A page is **not** widened.

The sequence, four runs, each after one change: PREMISE FAILED (no sidecars) → 106 findings
(incomplete) → 106 findings (slug vs path) → 8 findings (the two toggles) → **0 findings, PASS**.

---

## 4. `P2.5-G-03` — the unfiltered fragment run

**It is reproducible.** 27 of 29 declared surfaces, 107 captures, and a `measurements.json`
recording all 27 — against the committed `web-closure-frag-2026-11-10/after/measurements.json`,
which records **one** (the engineering closure report said six; the file on disk holds one, the
last `--only` run's).

The two that are not captured are reported with the reading that caused them, four times each:

- `customer-status-guest` — `container #customer-table td:has(.ss-badge__dot) is not in the DOM`;
- `flash-sale-status-cell` — `landed on /customer, asked for /flash-sale`: the FlashSale module is
  not activated for this merchant, and an unactivated module's gate answers a redirect at HTTP 200.

So the honest disposition for that directory's 29 surfaces is **27 evidenced, 2 captures-only with
a named reason** — not "6 evidenced and 23 attested".

One harness fix was needed first, and its failure mode is worth recording: `shoot-fragments.cjs`
boots the framework through `php -r` to encrypt a fixture order id; there is no `.env` here; the
first attempt died with `MissingAppKeyException` and then printed "no fixture order resolved, so
the {orderEnc} surfaces will report a premise failure" — which reads like a fixture with no orders
rather than a harness with no key. It now passes `APP_KEY` from the tracked `.env.testing`, whose
value is an all-zeros placeholder. `serve-dev.sh` needed the same remedy for the same reason, and
without it every route answered HTTP 500 showing only "Server Error", because `APP_DEBUG` is off.

---

## 5. The accessibility and contrast sweep: seven defects, found and fixed

| # | surface and combination | the reading | the cause, and the repair |
|---|---|---|---|
| 1 | `/warehouses/stock`, **dark** | **1.21:1** `rgb(232,234,237)` on `rgb(255,255,255)`, and 3.07:1 beside it | `AbstractPaginator::$defaultView` is `pagination::tailwind` and this admin has no Tailwind — but Bootstrap shares `bg-white`, so the paginator painted WHITE in both themes while its text came from the dark cascade. Six bare `->links()` call sites now name `layouts.global-pagination`; **five were latent**, their fixture data fitting one page |
| 2 | `/app-setting`, **dark** | **3.82:1** black on `rgb(129,96,108)` | `<span class="text-black">` inside `.btn-danger`. Removing the span alone makes it WORSE: the button's own pair measured ~1.04:1. Now `ss-btn ss-btn--danger`, whose fg and bg flip together |
| 3 | `/app-setting` | `a[href*=logo.png]` ×2, role=link, **name=""** | the `<img>` inside carried no `alt` |
| 4 | `/stock-report`, `/stock-reports` | `a.page-link` ×9, role=link, **name=""** | DataTables' `language.paginate` replaces the control's contents with a glyph. Six views now carry `<i aria-hidden="true">` + `<span class="ss-visually-hidden">`. Verified afterwards in the browser: role=link **name="Previous"** |
| 5 | `/order/create` | `button.remove-product` name="", `input.product-price` name="", `input.product-subtotal` name="", **and `input.product-qty` name=""** | four `<label class="form-label">` with no `for` that did not wrap their control — captions, not labels. Repaired in BOTH copies of the row: the Blade one and the JavaScript template `#add-product` appends |
| 6 | `order-note-author`, **dark**, both languages | **1.8:1** `#13525f` on `rgb(31,35,42)` | two Phase-2.5 repairs collided and the `!important` one won. See §5.1 |
| 7 | `order-view-modal`, **dark**, both languages | **2.5:1** `rgb(94,184,57)` on a composited WHITE background | `.btn-success`'s `--bs-btn-bg` is `var(--third-color)`, which resolves transparent, and `.modal-content` stays white in dark on these screens. Repaired at the call site with `ss-btn--primary` |

### 5.1 Two deliberate repairs collided, and neither author could have seen it

Three rules set the order status button's colour. The order was read from the browser
(`CSS.getMatchedStylesForNode`), not reasoned about, because neither colour could be found by grep:

    .ss-badge--warning                                 color: var(--ss-warning-fg)
    html[data-ss-theme="dark"] body .order_status_btn  color: var(--ss-fg)
                                                       background: var(--ss-surface-sunken)
    [data-ss-theme="dark"] .btn-info                   color: var(--ss-cyan-900) !important

The middle rule is a deliberate dark repair: a light label on a sunken surface. The last is a
different deliberate repair whose own note states its premise in terms — "`.btn-info` IS THE ONE
CHIP THE HOST DOES NOT CHANGE WITH THE THEME — it is `#e8f8ff` in both sheets" — and
`--ss-cyan-900` was chosen to clear 8.04:1 on exactly that pale chip. The premise is false wherever
something else replaces the background, and the rule above it does.

**The repair is a scope, not a colour:** `:not(.ss-badge)` on all four selectors. `.ss-badge` pairs
its own foreground with its own fill, which is what the `--ss-*-bg` / `--ss-*-fg` pairs are for.
Still one rule with one theme-independent colour, so `SoftButtonContrastOverrideTest` passes
unchanged.

### 5.2 Before and after, the same instrument

| | before (2026-11-02, 46 cells) | after (2026-12-01, 244 cells) |
|---|---:|---:|
| contrast findings | **266** in 25 colour-pair groups | **0** |
| nameless-control findings | 167 | **0** |
| fragment contrast findings | — | **4 → 0** |

The before side's 25 groups include `rgb(16,183,127)` on white at **2.59:1** on the sidebar links
of every surface, and icon-only table controls at **1.73:1**, **1.74:1** and **2.22:1**. A clean run
over four times as many cells is a verdict either way.

---

## 6. What is measured and NOT fixed, stated rather than dropped

**4293 small-target findings against the owner's 44px floor, in 121 distinct signatures.** Of
those, **656 findings in 15 signatures** are also under WCAG 2.5.8's 24px AA floor:

| signature | findings | surfaces |
|---|---:|---:|
| `input.select-row` | 152 | 11 |
| `a.ss-board__card-id` | 112 | 1 |
| `a.ss-link` | 92 | 5 |
| `input` | 84 | 21 |
| `button.btn.dropdown-toggle` | 56 | 2 |
| `a` | 34 | 4 |
| `a.ss-dt-ident__link` | 30 | 1 |
| `input.form-check-input` | 24 | 3 |
| `a.text-primary` | 16 | 2 |
| `input.form-check-input.page-checkbox` | 12 | 1 |
| `a.dataTable-sorter` | 12 | 1 |
| `input.form-check-input.code` | 12 | 1 |
| `button.note-btn.dropdown-toggle` | 12 | 1 |
| `a.ss-board__more` | 4 | 1 |
| `input.form-check-input.enable_product_variant` | 4 | 1 |

The largest are row-selection checkboxes and inline links. WCAG 2.5.8 exempts a target whose size
is constrained by the line-height of surrounding text, which covers some of the `a.ss-link`
population and none of the checkboxes. **Raising these is a table-density decision, not a defect
fix** — every merchant table would get taller rows — so it is reported with exact counts and left
for the owner. It is not a percentage and not a sample.

**An async table body is not in the DOM at `load`.** The page sweep waits for `load`; DataTables
fetches its rows afterwards. So a status badge inside a DataTable column is not measured by the
page sweep — which is where the two dark-mode fragment defects came from, and the argument for
keeping both harnesses rather than either.

---

## 6a. A regression the forward merge brought in, and the wrong cause it reported

Merging `origin/claude/zealous-faraday-lsli57` forward turned two Ui tests red on a layout that
still carried all fourteen of its attributes. **Both messages were wrong and both tests were right
to fail.**

    ToastContrastTest        "layouts/app.blade.php no longer carries `data-ss-admin` on <body>"
    DataTableEmptyStateTest  "the labels are not on the <body> tag … all 19 tables silently fall
                              back to the library's English"

`P02-G5` had added, inside the opening tag,
`data-ss-rail="{{ app(\App\Services\WorkspacePreferences::class)->get(…::RAIL) }}"`. **`->get`
contains a `>`**, so a census of the shape `/<body[^>]*\sdata-ss-…/` cannot cross it and the 13
attributes declared after it became unreachable. Measured on both versions, the attribute present
in both: pre-merge `174668c5a` **MATCH**, post-merge `95de83b7e` **NO MATCH**.

The call is now resolved in the layout's own `@php` block, which removes the hazard class rather
than patching the two regexes that happened to notice. **The layout is not this lane's and the
change is not this lane's** — the dev branch carries the two red tests, and the MSITES lane may
also be in that file; the integrator is told so in the commit.

The failure is silent in the direction that matters: a census that cannot reach an attribute
reports it ABSENT, which sends the next reader to the wrong file, and a census nobody has written
yet never sees the attribute at all. It is the markup sibling of CLAUDE.md's
eight-times-recorded comment-census failure — which then happened again inside the new test's own
premise, satisfied by this repair's own prose about `<body>`, and was fixed by asserting the
property instead of a string.

---

## 7. The ratchets this leaves behind

| test | what it pins |
|---|---|
| `tests/Unit/Ui/MerchantAdminPaginatorViewTest.php` | no merchant-admin view falls through to the Tailwind paginator; the framework default really IS Tailwind; the admin paginator keeps its 6 `aria-label`s |
| `tests/Unit/Ui/MerchantAdminAccessibleNamesTest.php` | the two logo links name themselves; every one of the 10 DataTables `paginate` blocks across 6 views carries a hidden label, counted per file; BOTH copies of the order product row label their 4 controls and name their remove button |
| `tests/Unit/Ui/OrderStatusBadgeOwnsItsColourPairTest.php` | the `.btn-info` override yields to `.ss-badge` on all four selectors; the badge tones pair their own fg and fill; the sunken-surface rule is present in BOTH the LTR and RTL host sheets; "Edit Order" uses a paired button |
| `tests/Unit/Ui/CaptureAssertionVerdictTest.php` | 21 cases over the capture comparator, including both directions of the two fragment rules |
| `tests/Unit/Ui/DeliveryBoyEmptyStateTest.php`, `MutedTextClassExistsTest.php` | the 2026-11-30 pair, now with a committed mutation script each |
| `tests/Unit/Ui/BodyTagCarriesNoBlockingAngleBracketTest.php` | no `>` inside either merchant layout's opening `<body>` tag, AND that the plain `[^>]*` census still reaches the last attribute on it |

Mutation scripts, each run one mutation at a time with its result recorded honestly:

    tests/Support/bin/mutate-p25-deliveryboy-empty-and-muted-class.py   10, ALL CAUGHT
    tests/Support/bin/mutate-p25-admin-paginator-view.py                10, ALL CAUGHT
    tests/Support/bin/mutate-p25-admin-accessible-names.py              11, ALL CAUGHT
    tests/Support/bin/mutate-p25-order-status-colour-pair.py              9, ALL CAUGHT
    tests/Support/bin/mutate-p25-body-tag-angle-bracket.py                6, ALL CAUGHT
                                                                       (+3 recorded as not
                                                                        catchable by design)

Three mutations SURVIVED a first draft and in each case the ASSERTION was tightened, never the
mutation weakened: a per-file "names some muted class" check that another site satisfied; an
`aria-label` presence check that five of six labels satisfied; and a token census that
`--ss-surface-sunken-removed` satisfied because the new name contained the old one as a prefix.
