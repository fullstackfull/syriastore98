> **This is a static design audit, committed as a WORK-LIST — claims to verify, not a licence to edit.**
>
> Produced by a ten-area multi-agent audit, each finding adversarially re-verified against the tree.
> **191 findings, 165 confirmed, 26 refuted (13.6% error rate).** Every row names a file and line, but
> these are the agents' claims: treat each as a lead to confirm by re-reading, exactly as the
> advisory review is treated. Several conventions of this project apply before any of it is acted on:
>
> - **The audit's `WAVE-4`…`WAVE-13` numbering is its OWN proposal and does NOT correspond to the
>   completed `P2.5-WAVE-N` commits** (which already cover the DataTable, empty state, type scale,
>   status-chip meter, finance money, loading state, Arabic info line, icon ratchet and Feather
>   retirement). When these are picked up, they get fresh P2.5 slice names.
> - **Two findings are already stale** — the audit snapshot predates `P2.5-WAVE-4b`, so it reports a
>   Feather kebab at `users/index.blade.php:99` and `deliveryboy/index.blade.php:45` that is now
>   `ti ti-dots-vertical`. §1.1 lists line drifts to re-anchor against before editing.
> - **Security-sensitive or tenancy-touching rows go through `tenant-authz-reviewer` first**, and the
>   TDD discipline is the stricter local form (after the fix, revert and confirm the test fails again).
> - **No `packages/workdo/` edit without an approved exception.**
>
> The genuinely high-value, independently-corroborated output is §2: **the 20 merchant tables that
> Wave 1's `.ss-dt-card-body`-scoped rules never reached.** That list overlaps my own census
> (`PHASE-2.5-TABLES-WAVE-1-DID-NOT-REACH.md`, 34 genuine misses) and sharpens it with verified line
> numbers — the two agree, which is the corroboration that makes it safe to act on first.

---

# Phase 2.5 — design work-list for the remaining merchant areas (waves 4 onward)

Source: ten area audits, each adversarially re-verified against the tree. Nothing below is proposed from a grep alone; every row names the file and line the verifier re-read.

---

## 1. Bottom line

**191 findings were checked. 165 survived. 26 were refuted outright. A further 6 sub-claims were struck inside findings that otherwise stand.** Error rate on whole findings: 13.6%.

| Area | Checked | Confirmed | Refuted |
|---|---|---|---|
| orders | 32 | 27 | 5 |
| commerce-cfg | 30 | 23 | 7 |
| customers | 27 | 25 | 2 |
| settings | 22 | 19 | 3 |
| shell | 20 | 16 | 4 |
| staff | 16 | 15 | 1 |
| products | 15 | 12 | 3 |
| catalogue | 11 | 10 | 1 |
| reports | 10 | 10 | 0 (5 sub-claims struck) |
| components | 8 | 8 | 0 |
| **total** | **191** | **165** | **26** |

What the error pattern says about reliability:

- **Evidence quality is high.** Every one of the 191 `evidence` strings was found verbatim at its named line, in all ten areas. No finding was refuted for quoting text that does not exist, except where the audit snapshot predated a commit (two cases, below).
- **Nearly every refutation is a reachability or cascade failure, not a taste disagreement.** 11 of the 26 refuted findings describe markup no merchant can execute: orphaned partials (`resources/views/partision/settingPopup.blade.php:10`, `resources/views/layouts/includes/alerts.blade.php:32`), empty controller stubs (`resources/views/wishlist/create.blade.php:38`, `resources/views/wishlist/show.blade.php:1`), uncalled routes (`resources/views/country/tab.blade.php:33`, `resources/views/country/filter.blade.php:1`), a `@push` to a stack with no `@stack` (`resources/views/order/createOrder.blade.php:270`), and dead CSS whose selector matches no element (`resources/views/woocommerce/product.blade.php:32`, `resources/views/shopify/customer.blade.php:32`). A further 5 are unreachable default branches or a cascade the audit read in the wrong direction.
- **The dead-view check exists in the pipeline and was applied inconsistently.** `resources/views/product/sku_combinations_edit.blade.php:3` correctly discloses "NO live screen"; two findings in the same area claim live screens for views their controllers never render.
- **Three refutations trace to the stylesheet being read as live CSS when it was commentary.** `public/css/store-syria-ds.css` carries long rationale blocks that quote the rules it removed; the refuted `public/css/store-syria-ds.css:2262` finding cited two "sibling" RTL resets that sit inside a comment block (1377–1402) documenting a rule P2.5-WAVE-6 deleted.
- **Two refutations are pure snapshot staleness** — `resources/views/users/index.blade.php:99` and `resources/views/deliveryboy/index.blade.php:45` both report a Feather kebab that P2.5-WAVE-4b already replaced with `ti ti-dots-vertical`.

### 1.1 Re-anchor before editing

Three measured drifts. Any work-list row quoted straight into an editor will land on the wrong line.

- **`resources/views/users/index.blade.php` is +5 for every line ≥ 99** (a 5-line P2.5-WAVE-4b comment now occupies 99–103). Corrections: `ti-key` 114→**119**; `ti-road-sign` 149/155/161→**154/160/166**; `<h3 class="h4 mt-2 text-primary">` 203→**208**; `<h3 class="h6 mt-4 mb-2">` 222→**227**.
- **`app/Helper/helper.php` is cited at two incompatible line sets.** reports places `buildDataTable()` at 2985 and `dataTableEmptyState()` at 3031; catalogue places `dataTableEmptyState()` at 3031–3080 and the two language keys at 3140–3141; commerce-cfg places `buildDataTable()` at 3081, `processing` at 3106, the chevrons at 3108–3109. The reports verifier measured its own citations 5–6 lines low. Re-read the file; the substance (one builder, two distinct language keys, per-table icons) is confirmed three times over.
- **`public/css/store-syria-ds.css` citations are systematically off.** `.ss-skeleton` is **1575** (not 1543). `.ss-empty` is **1551–1571** (not 1519–1539). `--ss-type-section` is declared at **4916** and bound to `.ss-card__title, .ss-attention__title` at **4926–4929** (not 4884 / 4894–4897). The 14px page-title note is **4878–4912** (not 4855–4867); the `!important` that wins it is **4919–4924** (not 4887–4888). The WAVE-3 `<h4 class="m-0">` note is **4886** (not 4856).
- One path is unusable as written: catalogue's row 11 says `resourcesses/views/product_brand/index.blade.php`. The real file is **`resources/views/product_brand/index.blade.php:87`**, where the evidence is verbatim.
- One cross-file pointer is wrong: the `rgb(34,36,44)` dark-page measurement cited "this file's own comment at line 503" for `resources/views/partision/header.blade.php:187`; that file is 418 lines, and the comment is at `resources/views/layouts/app.blade.php:503`.

---

## 2. THE TABLE-NOT-WRAPPED LIST

P2.5-WAVE-1's 51 rules are scoped to `.ss-dt-card-body`. I verified the scope boundary directly: **`ss-dt-card-body` appears in exactly two views in the entire tree** — `resources/views/components/datatable.blade.php:37` (`<div class="card-body table-border-style ss-dt-card-body">`, the emitter that serves the 66 DataTables rendered through `<x-datatable>`) and `resources/views/reports/stock_report.blade.php:174/204/233`. Everything below is outside that scope and therefore received **none** of Wave 1: no 13px semibold headers, no row rule, no hover, no pinned action column, no `--ss-dt-card-bg` dark-mode hook, no tabular money.

**20 tables on 20 render sites, across 6 areas.** All 20 lines were re-read today and all 20 match verbatim; none of the 20 files contains `ss-dt-card-body`.

| # | File | Line | Markup | Screen it renders |
|---|---|---|---|---|
| 1 | `resources/views/order/view.blade.php` | 380 | `<table class="table">` | Order Detail — the order line-items table, the most-opened order surface. Parent chain `.ss-card__body` (356) → `.table-responsive` (379) |
| 2 | `resources/views/order/order_show.blade.php` | 111 | `<table class="table modal-table">` | Quick-view modal — **two entry points**: the eye action on the order list (`resources/views/order/action.blade.php:77`) and on the order grid (`resources/views/order/grid.blade.php:181`) |
| 3 | `resources/views/order/refund_details.blade.php` | 103 | `<table class="table">` | Order Refund Request detail — the refunded line items and amounts, on the screen that restocks goods and pays money out. `.card-body` (101) → `.table-responsive` (102) |
| 4 | `resources/views/order/show.blade.php` | 1 | `<table class="table datatable">` | Bank-transfer approval modal, rendered by `App\Http\Controllers\BankTransferController:118`. No wrapper at all. The `datatable` class is inert — `public/js/custom.js:12` initialises `.dataTable` (capital T) |
| 5 | `resources/views/roles/create.blade.php` | 47 | `<table class="table table-striped mb-0  mt-3" id="dataTable-1">` | Create Role xl modal (`roles/index` → `data-url=roles.create`). Sits in `card` / `px-0 card-body` (20/33) |
| 6 | `resources/views/roles/edit.blade.php` | 50 | same | Edit Role xl modal (`resources/views/roles/action.blade.php:20` → `data-url=roles.edit`). With #5 this is the entire role-permission UI |
| 7 | `resources/views/customer/view.blade.php` | 47 | `<table class="table mb-0 dataTable" id="pc-dt-export">` | `customer.show` — the per-customer orders table. `.card-body table-border-style` at 45 |
| 8 | `resources/views/store/view-storelinks.blade.php` | 2 | `<table class="table dataTable">` | Store-links modal (`StoreController.php:964`, route `stores.link`) — **two entry points**: `store/index.blade.php:93-99` and `store/action.blade.php:31-37`. Has no `.card-body` at all, only `.table-responsive.ecom-data-table` (1) |
| 9 | `resources/views/store/custom_domain.blade.php` | 39 | `<table class="table mb-0 dataTable">` | `store.customdomain`. `.card-body table-border-style` at 36 |
| 10 | `resources/views/store/subdomain.blade.php` | 38 | `<table class="table mb-0 dataTable">` | `store.subdomain`. `.card-body table-border-style` at 36. Reached from #9 by a button, so a merchant sees both generations in one click |
| 11 | `resources/views/email_templates/index.blade.php` | 57 | `<table class="table mb-0 dataTable">` | `/email-template` — the one hand-rolled table in the settings area. Wears `dataTable`, sits in `.card-body table-border-style` (55) |
| 12 | `resources/views/woocommerce/product.blade.php` | 59 | wrapper: `<div class="card-body table-border-style">` | WooCommerce Product import |
| 13 | `resources/views/woocommerce/category.blade.php` | 59 | same | WooCommerce Category import |
| 14 | `resources/views/woocommerce/coupon.blade.php` | 60 | same | WooCommerce Coupon import |
| 15 | `resources/views/woocommerce/customer.blade.php` | 65 | same | WooCommerce Customer import |
| 16 | `resources/views/shopify/product.blade.php` | 16 | same | Shopify Product import — **and on a different table engine**: `class="table dataTable"` is picked up by `public/js/custom.js:12-18` and handed to simpleDatatables, not DataTables |
| 17 | `resources/views/shopify/category.blade.php` | 18 | same | Shopify Main Category import (simpleDatatables) |
| 18 | `resources/views/shopify/sub_category.blade.php` | 16 | same | Shopify Sub Category import (simpleDatatables) |
| 19 | `resources/views/shopify/coupon.blade.php` | 17 | same | Shopify Coupon import (simpleDatatables) |
| 20 | `resources/views/shopify/customer.blade.php` | 22 | same | Shopify Customer import (simpleDatatables) |

Two of the 20 are shared modal partials reached from two screens each (#2, #8), so the 20 tables are visible from **22 entry points**.

One consequence rides on this list and is worth stating separately: **the only live `text-transform: uppercase` in the merchant admin reaches merchants through four of these tables.** `public/assets/css/style.css:27498` (`.table thead th`, rule opens at 27493) is carried identically by `public/assets/css/style-rtl.css:27444`, so the Arabic page loads it too, while the design system's undo is scoped `.ss-dt-card-body table.dataTable > thead > tr > th { text-transform: none !important }` at `public/css/store-syria-ds.css:4747-4748`. Wrapping #7, #9, #10 and #11 fixes the case asymmetry as a side effect. Do not edit the vendored sheet.

### Excluded from the list, with the reason

- **`resources/views/reports/stock_report.blade.php:261`** — filed as `table-not-wrapped`; label struck. Line 261 is a JS initialiser, and all three tables **are** inside `.ss-dt-card-body` (174, 204, 233 — re-read today). The real defect is that they bypass `buildDataTable()`, so they get no `ss-colvis`, no `ss-density` and no `stateSave`. It belongs in the reports wave as a toolbar gap. Struck so nobody is sent to wrap tables that are already wrapped.
- **`resources/views/country/index.blade.php:181/246/310`** (3 tables) — markup is genuinely unwrapped, but `app/Http/Controllers/CountryController.php:20` gates `index()` on `auth()->user()->type == 'super admin'` (verified today), and the view's own DataTables initialiser is wrapped in the same test at 337. Operator UI — Phase 06, not Phase 2.5.
- **`resources/views/country/tab.blade.php:33/82/141`** and **`resources/views/country/filter.blade.php:1`** — unreachable. `route('country.tab')` and `route('get.country')` have no caller in any first-party Blade or JS; `tab.blade.php` additionally throws on `$data['country_tab']` (34) because `CountryController.php:158` passes `dataTable`. The State-tab filter is a full-page GET (`country/index.blade.php:212`). Deletion decisions, not design edits.
- **`resources/views/product/sku_combinations_edit.blade.php:3`** — the only raw `<table>` in the products area and genuinely outside the wrapper, but the view is dead: `grep -rn sku_combinations_edit` over `*.php`/`*.js` outside `vendor/` returns zero (re-run today). It also uses `<td>` for header cells (6–20), so it would need markup repair before styling could help it.
- **`resources/views/components/ss/bar-chart.blade.php:264`** (`<table class="ss-table">`) — by design, not a miss. `.ss-table` has its own complete ruleset at `public/css/store-syria-ds.css:1347-1426` including `text-align: start` and its own RTL arm; `store-syria-ds.css:3779` states the division in words. Same for `resources/views/order/partials/preview.blade.php:181`, and for the two print documents (`order/shippinglabel.blade.php:277/308`, `order/receipt.blade.php:198`) where the Wave-1 card rules would be wrong.

**Four areas have no unwrapped table at all**, and the censuses are auditable: catalogue (37 files, zero raw `<table>`, all ten lists through `<x-datatable>`), shell (22 files, the shell renders no table of its own), components (two table renders, both correctly housed), and reports under a strict reading.

---

## 3. Proposed waves 4 onward, by merchant area

Ordered by distinct render sites changed, weighted by the highest severity present — not by area size. Counts sum to the 165 survivors.

### WAVE-4 — Shell (16 findings, every merchant screen)

`resources/views/layouts/` + `resources/views/partision/`. Highest reach in the audit: `layouts/app.blade.php` is the layout for all 334 screens that set `@section('page-title')`, and `layouts/guest.blade.php` for the 5 auth screens.

- **icon-coherence (6)** — `layouts/cookie_consent.blade.php:143` (a U+1F4E2 loudspeaker emoji in the cookie-preferences title, plus a stray `" . "`; included by `app.blade.php:864` and `guest.blade.php:520`); `partision/menu-tree.blade.php:71` (Feather chevron in the same `<a>` as a Tabler item icon at 65, on every expandable sidebar group); `partision/header.blade.php:252` (four inline SVGs pasted from a React `CustomIcons.tsx` at 252/259/300/393 carrying hard-coded `stroke="#060606"`, plus a bespoke filled glyph at 183–188, beside eight Tabler glyphs at 113/118/141/230/267/328/342/395); `partision/command-palette.blade.php:165` (Unicode dingbats U+2605/U+2606 at 165/192/207 where `ti-star`/`ti-star-off` exist); `partision/command-palette.blade.php:132` (all four Quick-create rows render a typographic `+` from `app/Services/MerchantQuickActions.php:72/81/93/102`, two inches from `header.blade.php:267`'s `ti ti-plus`); `layouts/app.blade.php:152` (four icon families loaded at 150–153, repeated at `partision/head.blade.php:40-43`).
- **offbrand-colour (4)** — `layouts/global-pagination.blade.php:53` (eight hard-coded `fill="#060606"` at 53/54/62/63/92/93/101/102 on the numbered pager, no `.page-link svg` rule in any loaded sheet, against `--bs-pagination-bg: #1c232f` at `style-dark.css:5395` = **1.2806:1**; the Prev/Next arrows above are overridden by `custom.css:3589`, so one pagination block is coloured by two mechanisms); `public/css/custom-color.css:26` (`rgba(146,44,136,0.3)` pre-rebrand magenta glow under every active and hovered sidebar item, with the same tint still at :15; `body.custom-color` is the merchant default per `app.blade.php:42-43`); `layouts/guest.blade.php:332` (the auth layout's own 77-line `<style>` 250–327, four live hard-coded colours, dark branch 328–335 overriding only `background-color` to `#292a33`, while `store-syria-ds.css` is linked at 243); `partision/header.blade.php:187` (filled `#060606` Clear Cache glyph, ≈1.31:1 on the dark page; `style-dark.css:16844-16849` sets `stroke` only — operator-gated at 163, so low).
- **type-scale (2)** — `layouts/app.blade.php:653` (three shared ajax-popup containers title the same dialog at two levels: `h4` at 621/640, `h5` at 653; `public/js/custom.js` binds `a[data-ajax-popup="true"]` twice, at 35 → `#commanModel` and 428 → `#commonModal`, so POS dialogs really do title at h5); `layouts/app.blade.php:577` (the page title still carries `.h3` and renders correctly only because `store-syria-ds.css:4919-4924` wins on `!important` at an equal-specificity tie — latent, not live).
- **uppercase-arabic (1)** — `layouts/guest.blade.php:264` (`text-transform: capitalize` on `.lnding-menubar li a`, overriding merchant-authored labels from `guest.blade.php:377`).
- **missing-states (2)** — `layouts/app.blade.php:834` (sidebar search hides every non-matching `.dash-item` with no empty state and no counter; `partision/menu-zones.blade.php:31-38` records that zone headings hide too, so the sidebar goes fully blank; the state belongs in `partision/sidebar.blade.php`, which renders `#sideBarsearch` at 123 and `ul.dash-navbar` at 151); `partision/footerlink.blade.php:292` (the header store-switcher filter — the tenant-change control — sets `display:none` on every non-matching row with no no-results message; input at `header.blade.php:331`, list at 333).
- **rtl-physical (1)** — `layouts/app.blade.php:357` (`float : right;` chosen from `app()->getLocale()` at 354, while `dir` comes from `$setting['SITE_RTL']` at 85 — two independent signals, so `SITE_RTL` on with locale `en` gives `dir="rtl"` with `float: left` (364); `float` has no logical form).

**Shared partials doing the work:** `cookie_consent.blade.php` (every merchant screen + 5 auth), `menu-tree.blade.php` (the sidebar renderer), `header.blade.php` (`app.blade.php:563`, `main.blade.php:22`), `command-palette.blade.php` (`app.blade.php:703`), `global-pagination.blade.php` (5 list screens: `customer/grid:137`, `users/index:234`, `order/grid:220`, `store/index:213`, `product/list:164`), `custom-color.css` (`app.blade.php:147`).

**What a merchant sees change:** no cartoon emoji in the cookie dialog; one chevron family in the sidebar, mirrored in Arabic; a header toolbar that reads as one icon set; the active sidebar item haloed in brand blue instead of the old magenta; page numbers visible in dark mode; a sidebar search that says when nothing matched.

**Also fix while in the file (not design findings, measured):** `layouts/includes/alerts.blade.php:3-24` ships six hard-coded English toast titles including a misspelled `'Falied!'`; `partision/footer.blade.php:4` is still WorkDo demo text (`© 2021, made with by Joseph`) with four dead `href="javascript:"` links; `partision/footerlink.blade.php:16` still falls back to `config('app.name', 'E-CommerceGo')` where `guest.blade.php:499` was corrected to `config('platform.brand_name')`; `partision/head.blade.php:52` requests the misspelled `css/custome.css` (404) and :63 emits `<link rel="stylesheet" href="">`; `layouts/cookie_consent.blade.php:76` hard-codes `current_lang: 'en'` and passes only an `'en'` language object (109–158), so the whole consent surface is untranslated English on an Arabic admin; `layouts/guest.blade.php:453` nests the `navbar-toggler` inside the `#navbarTogglerDemo01` collapse it opens (371–458), so the login nav cannot be opened below `md`. **Delete rather than restyle:** `partision/add.blade.php` (referenced nowhere, nine hard-coded promo colours), `layouts/theme_layout.blade.php` (extended by nothing), `layouts/navigation.blade.php` (included by nothing; 100 lines of Breeze Tailwind + Alpine, neither loaded), and `partision/settingPopup.blade.php` with its unconditional include at `app.blade.php:669`.

### WAVE-5 — Orders (27 findings, ~11 surfaces, the money paths)

- **icon-coherence (6)** — `resources/views/cart/action.blade.php:6` (`fa fa-paper-plane` beside `ti ti-trash` at 22, per row of the Abandon Cart DataTable via `app/DataTables/AbandonCartDataTable.php:37`); `cart/action.blade.php:13` (a raw inline FontAwesome-grid SVG, `viewBox 0 0 448 512`, inside an `<i>` with no class — a third construction in one row); `order/view.blade.php:147` (**`fa fa-check` as the glyph for "Cancel Order"**, differing from "Delivered" at 137 only by `text-danger`; repeated at 181 for "Return Order" — a checkmark on a money-destructive action, and colour-only distinction); `order/view.blade.php:126` (`fa fa-spinner`, the universal busy glyph, as the icon for "Shipped"); `order/view.blade.php:176` (one `ti ti-refresh` among six FontAwesome solid glyphs at 110/116/126/137/147/181); `cart/product.blade.php:5` (an `<i>` with a tooltip and title but no icon class — a zero-width trigger, per row).
- **rtl-physical (3)** — `order/view.blade.php:206` (`'style' => 'padding-right: 35px !important;'` on the delivery-boy select, where `public/css/store-syria-ds.css:971-980` gives `.ss-select` a logical `padding-inline-end` and moves the chevron to `background-position: left` under `[dir="rtl"]` at 980 — so Arabic reserves 35px on the chevron-free side); `order/view.blade.php:110` (inline `margin-left: -5px` overriding the logical `me-1` on all seven menu rows 110/116/126/137/147/176/181 — inline beats the class in both directions); `order/createOrder.blade.php:299` (`right: 10px !important` on the Select2 arrow — latent, inside the dead stack below).
- **offbrand-colour (4)** — `order/refund_details.blade.php:166` (`background: #f5f5f5` on the panel holding the refund reason and the customer's evidence images); `order/view.blade.php:247` (`#E8F8FF` chip with an `#002332` SVG inside, duplicated at `refund_details.blade.php:24-26`); `order/view.blade.php:302` (`rgba(255,174,189,0.41) !important` + `#D80027` SVG, duplicated at `refund_details.blade.php:62-66`; the `!important` puts it beyond any theme); `order/createOrder.blade.php:318` (`#2152ff`, the Soft-UI template blue, as the highlighted Select2 option).
- **type-scale (4)** — `order/view.blade.php:107` (an inline `font-size: 14px` on the Set-order-status menu header — the exact value the design system's own note removed from the page title); `order/view.blade.php:354` (`<h4 class="mb-0">` card title off the scale, with 606, `refund_details.blade.php:99` and :164; `--ss-type-section` is bound only to `.ss-card__title, .ss-attention__title` at `store-syria-ds.css:4926-4929`); `order/refund_details.blade.php:33` (`<dt class="col-sm-3 h6 text-sm">` ×14 in this file, ×14 more in `order/order_show.blade.php:13-80`, plus the line-item spans at `view.blade.php:420`, `order_show.blade.php:170`, `refund_details.blade.php:116` — two competing vendored utilities, `.text-sm` wins at `0.75rem !important`); `order/grid.blade.php:164` (an `<h4>` used purely as a wrapper around a `btn-sm text-sm` anchor — low).
- **table-not-wrapped (4)** — rows 1–4 of §2.
- **uppercase-arabic (3)** — `order/shippinglabel.blade.php:188` (`__('FROM')` baked ALL-CAPS against its twin `To` at 234; `en.json:1472` returns `"FROM"`, `ar.json` returns `من` — Arabic is unicameral, so the pair carries different emphasis in English only); `order/shippinglabel.blade.php:280` (`ITEM`, `QUANTITY:`, `TOTAL:` at 280–282 against sentence case at 311–312 on the same document); `order/receipt.blade.php:191` (`__('SALE RECEIPT')`, `ar.json:1158` = `إيصال البيع` — low).
- **missing-states (3)** — `order/grid.blade.php:31` (a bare `@foreach` at 32, no `@forelse`/`@empty` anywhere in the file, and `$orders->links(...)` at 220: an empty result is a void div above a pagination bar, and the grid is the only one of three order presentations with no empty state); `order/refund_details.blade.php:203` (**all four money-path buttons emitted visible then hidden in `$(document).ready()` at 268 from a status the server already had at 269** — so every load flashes Accept / Cancel / Manage Stock / Refund Amount before three vanish; the strings `disabled` and `prop(` appear nowhere in the file, and these are `<button type="button">`, so `public/js/loader.js` does not cover them, as the file itself records at 229–231); `order/kanban.blade.php:87` (`'No orders match these filters.'` under a bare `@if ($ssTotal === 0)` at 84 with no test for whether a filter is active — the "nothing yet" vs "a filter hid everything" distinction, inverted; the per-column state at 121 is correct).

**Shared partials:** `cart/action.blade.php` and `cart/product.blade.php` (once per Abandon Cart row), `order/order_show.blade.php` (one modal, two list screens).

**One fix supersedes three rows:** `order/createOrder.blade.php:264` pushes to `@push('custom-styles')`, and the string `custom-styles` occurs exactly once in the first-party codebase — that push. There is no `@stack('custom-styles')`. The whole 57-line block (265–321) is inert and the four Select2 controls render as raw unstyled Select2 chrome. Fix the stack name first; `:318` and `:299` are then one edit, and the refuted `:270` row disappears.

**What a merchant sees change:** "Cancel Order" stops wearing a checkmark; the status menu reads as one icon set with its labels intact in Arabic; the refund screen stops flashing four buttons it is about to hide and stops accepting a second click; the detail page's line-items table and the quick-view modal look like the rest of the product; an empty order grid says so.

**Carry forward, not design rows:** `order/view.blade.php:707`'s submit `value="Create"` has no `__()` and the textarea placeholder at 682 is untranslated — put these on an i18n row (the missing-states claim on the same line was refuted: `public/js/loader.js:14` → :100 raises the full-viewport `#loader` scrim at `layouts/app.blade.php:664-666`). `order/order_show.blade.php:193` wraps the download cell in `@if ($product || $variant)` around `@if ($order['order_status'] == 1)` (194) while the header asks only the second (117–119), so a delivered order naming a deleted product emits 3 cells against 4 headers — `order/view.blade.php:430-442` records fixing exactly this on the other panel. `order/create.blade.php` and `order/edit.blade.php` are dead coupon forms in the order folder.

### WAVE-6 — Customers, delivery boys and stores (25 findings, ~14 surfaces)

- **table-not-wrapped (4)** — rows 7–10 of §2.
- **uppercase-arabic (1)** — `public/assets/css/style.css:27498`, reaching merchants only through those four tables (see §2).
- **type-scale (7)** — `store/custom_domain.blade.php:37` (a 300-character cPanel/Plesk instruction paragraph marked up as `<h6 class="text-muted text-sm my-2">`, so the screen's only instructions render at 12px; `x-ss.help` exists for this); `customer/view.blade.php:72` (`h6 text-sm` on the order Date cell — `.text-sm` is `!important` so `.h6` is inert and one column renders 12px); `store/plan.blade.php:7` (`.f-12` beats the `.h6` beside it on source order, so the plan name is smaller than the labels under it); `store/plan.blade.php:17` (`.h6` + `.f-14` on three quota labels, 23 and 29 identical, with `.text-lg` above them — three size mechanisms on one card); `customer/timeline.blade.php:20` (four hand-rolled KPI tiles, h6 label + h3 value at 20/21, 33/34, 44/45, 55/56, the h3 forced to 24px by `public/css/custom.css:1968-1970`, while `resources/views/components/ss/stat.blade.php` exists); `customer/timeline.blade.php:507` (the "has not registered" note at the vendored h2, up to 1.75rem — larger than `--ss-type-page` 1.5rem, so a status note outranks the page title, and it is the area's only empty-ish state with no `.ss-empty`, no icon, no next action); `deliveryboy/index.blade.php:85` (`<h4 class="mt-2 text-primary">` card subject, with `store/index.blade.php:142` — low).
- **missing-states (6)** — `customer/grid.blade.php:71`; `store/index.blade.php:35` (**the worst of the three card grids**: the live client-side filter at 246 toggles `.user-card` with no no-results branch, leaving only the permanent Create tile at 196–208); `customer/view.blade.php:60` (seven headers over an empty body; same at `store/custom_domain.blade.php:48`, `store/subdomain.blade.php:47`, `store/view-storelinks.blade.php:11`); `customer/timeline.blade.php:67` (the `@else` at 505 answers "never registered", not "no activity" — the commonest empty case has no state); `customer/index.blade.php`'s `if (response.condition && response.condition.length > 0)` branch (filter operator/value controls injected with no loading treatment; **cited by fragment, not by line, since 2026-12-06** — `D-L-AOV-3` inserted a denomination note above it and moved the branch, so the `:181` that stood here, and the `customer/index` 143/181 pair below, point at unrelated code; the claim is unchanged — **seven** `fadeOut`-without-`fadeIn` sites, not three: `customer/grid` 161/199/270, `customer/index` 143/181, `store/index` 236, `store/list` 57); `deliveryboy/create.blade.php:47` (no submitting state on any of the eight forms: `deliveryboy/edit:43`, `deliveryboy/reset:26`, `store/create:94`, `store/edit:41`, `store/user-create:42`, `store/reset:19`, `customer/create:106`). `@forelse`/`@empty` appears **zero** times in all 25 files of the area.
- **offbrand-colour (3)** — `public/css/custom.css:1973` (seven unrelated hard-coded hues `!important` for the timeline date pills: `#4CAF50`, `#607D8B`, `#32d7a2`, `#9E9E9E`, `#FFC107`, `#795548`, `#2196F3` at 1973–1997, used only by `customer/timeline.blade.php`, no dark arm); `public/css/custom.css:2212` (`#f5f5f5` on `.upgrade-plan-model-card`, no `data-ss-theme` rule in either sheet, so every plan card stays light grey inside a dark modal while its text follows the theme); `customer/timeline.blade.php:78` (**42** `fill="black"` across 14 inline SVGs, on chips whose own grounds are hard-coded at `custom.css:1830-1847`).
- **icon-coherence (3)** — `store/user-create.blade.php:6` (`fas fa-robot`, duplicated at :14, `store/create.blade.php:19/29`, `store/edit.blade.php:6/13`; this partial is reached from four screens — `store/index:16`, `store/list:17`, `store/custom_domain:22`, `store/subdomain:22` — and is plan/principal-gated); `customer/timeline.blade.php:74` (14 hand-drawn inline SVGs on **six** distinct viewBoxes beside four Tabler icons at 18/31/42/53 — all render at `width="13" height="14"`, so what differs is internal scale and apparent stroke weight, not box size); `store/view-storelinks.blade.php:27` (`far fa-copy`, FA Regular 400 — a third stroke construction, bundled and really rendering).
- **rtl-physical (1)** — `store/plan.blade.php:34` (`style="top: 10px; right: 10px; border-radius:5px 0 0 5px"` — the only live physical-property defect in the area, because the `custom.css`/`rtl-custom.css` swap at `layouts/app.blade.php:181-189` cannot reach an inline attribute; the verifier diffed every class the area owns across both sheets and found one comment-only difference).

**What a merchant sees change:** four tables join the rest of the product; the customer timeline stops being a Material Design demo; the plan-upgrade dialog works in dark mode; the Users grid says when its search matched nothing; domain setup instructions are readable.

**Re-scope, do not drop:** `store/plan.blade.php:35` (`fas fa-circle` + `text-primary` inside a `bg-primary` parent) is a **light-mode-only** invisibility — `public/css/custom.css:5291` and :5339 override `.text-primary` first-party in dark mode, so the "no override outside `.dash-header`" premise is false. Keep the edit, drop the rationale. Also `store/create.blade.php:94` ships `value="Create"` with no `__()`.

**CORRECTIONS TO THIS ROW, measured 2026-11-07 while working it (P2.5-WAVE-6a).** The audit's own
rule is that every row is a claim to confirm by re-reading; three of these did not survive that.

1. **`missing-states` is wrong about the four tables it names.** `customer/view.blade.php:60`,
   `store/custom_domain.blade.php:48`, `store/subdomain.blade.php:47` and
   `store/view-storelinks.blade.php:11` are described as "seven headers over an empty body". They
   are not bodiless: all four carry `class="dataTable"`, `public/js/custom.js:12-18` initialises
   every such table with `simple-datatables`, and the library writes its own
   `<tr><td class="dataTables-empty" colspan="N">` with a correct colspan. The real defects were
   that the label was the library's hard-coded ENGLISH `"No Data Found"` and that the cell was
   unstyled — both now fixed for all **17** such tables at the one init site, not four.
   **`@forelse`/`@empty` would have been an actively wrong fix here**: the library rebuilds the
   tbody from the rows it parses, so a hand-written empty row becomes a *data* row, counted in
   "Showing 1 to 1 of 1 entries" and sortable. The `@forelse`-zero census is accurate; the
   conclusion drawn from it is not.
2. **`offbrand-colour` row 1 is stale in both halves.** It names seven hues at `custom.css:1973-1997`
   — `#4CAF50`, `#607D8B`, `#32d7a2`, `#9E9E9E`, `#FFC107`, `#795548`, `#2196F3`. Only `#795548` is
   still in the file; the other six were replaced by a later repair. And "no dark arm" is false:
   `custom.css:5291-5341` carries one for `.tl-box`, `.time`, `.tl-btn`, the rail and the
   `support-time` pseudo-elements, guarded by `DarkTimelineSurfaceContrastTest`.
3. **The date pills now PASS.** White on each of the eight grounds a pill can take gives 4.53:1 to
   6.55:1 against a 4.5:1 bar (10px/600 is small text). The claim that their contrast failure was
   still open appeared in `custom.css`, in `rtl-custom.css` and in that test's docblock; all three
   were corrected, and the measurement is recorded at `custom.css:1972`.

The `type-scale`, `icon-coherence` and `rtl-physical` rows were NOT re-checked and are untouched.

### WAVE-7 — Commerce configuration: imports, shipping, tax, payment (23 findings, 9 import screens + 6 modal forms)

Ranked above settings on the strength of nine §2 table rows and five screens with no empty state at all.

- **table-not-wrapped (9)** — rows 12–20 of §2. The five Shopify views additionally run a different table engine, which is why `shopify/product.blade.php:85` has to poke `.dataTable-info` by hand and writes an untranslated `'Showing ' + totalEntries + ' entries'`.
- **missing-states (4)** — `woocommerce/product.blade.php:177` (**only `emptyTable` is set; `zeroRecords` is left at DataTables' English default** on 4 merchant tables — `category:153`, `coupon:181`, `customer:183` — so a merchant who filters to nothing is told in English there is no data at all; `ar.json` has "No data available in table" and no "No matching records found". The same four pass `processing: true` with no `processing` key, regressing the P2.5-WAVE-8 fix; `buildDataTable()` sets all three); `shopify/product.blade.php:30` (bare `@foreach`, no empty state in **any** of the five Shopify views: `category:30`, `sub_category:29`, `coupon:32`, `customer:36`); `shippingzone/create.blade.php:45` (the dead-loader cascade pattern, six sites: `shippingzone/edit:57`, `taxes-method/create:69` and :104, `taxes-method/edit:70` and :105 — `fadeOut` on success, never `fadeIn`, no error branch, so a failed request leaves the dependent select silently empty); `payment/nmi-payment.blade.php:104` (bare submit with no state — representative of 15 modal forms: `taxes/create:9`, `taxes/edit:10`, `shipping/create:28`, `shipping/edit:23`, `shippingzone/create:27`, `shippingzone/edit:39`, `shipping_method/edit:49`, `shipping_method/free_shipping:21`, `shipping_method/local_shipping:15`, `taxes-method/create:53`, `taxes-method/edit:54`, `webhook/create:37`, `webhook/edit:39`, `country/create:11`, `country/edit:11`).
- **icon-coherence (3)** — `shipping/create.blade.php:8` (`fas fa-robot`, with `shipping/edit.blade.php:6` the only two non-Tabler icons in 52 files; plan-gated at line 3); `woocommerce/product.blade.php:173` (pagination hard-coded to physical `ti-chevron-right`/`-left` at 173–174, so Arabic's Next points backwards; 7 tables, and the arrows are the only label — `app/Helper/helper.php` pairs each chevron with an `ss-visually-hidden` `__('Next')`/`__('Previous')`); `shopify/coupon.blade.php:36` (a hard-coded `ti-currency-dollar` for every fixed-amount discount — **but the amount comes from Shopify's `price_rules` API and is denominated in the Shopify store's currency, so substituting the local `CURRENCY_NAME` glyph would be wrong in a new way**; the correct fix is the API's currency or no glyph).
- **offbrand-colour (3)** — `payment/nmi-payment.blade.php:15` (`#ffffff` + `#000000` at 15/17 and again at 43/44 for `.form-control`; the file has no `@extends` and loads only the theme sheet at 5–7, so no `--ss-*` token is in scope); `payment/nmi-payment.blade.php:24` (hard-coded `rgba(149,157,165,0.2)` shadow — low); `payment/razorpay.blade.php:48` (`"color": "#528FF0"` theming the Razorpay overlay — storefront checkout, Phase 03; **drop this row first if the wave is scoped strictly to merchant admin**).
- **rtl-physical (2)** — `payment/authorizenet.blade.php:2` (`<html lang="en">` with no `dir` on a full standalone document, which also loads Google Fonts Poppins at 11 and never loads `store-syria-ds.css`); `country/index.blade.php:216` (`float-right`, which exists in the vendored theme only as a descendant selector — operator-only screen, low).
- **type-scale (1)** — `shopify/product.blade.php:17` (`<h5></h5>`, an empty heading used as a vertical spacer, on **nine** screens: `shopify` 17/19/17/18/23 and `woocommerce` 60/60/61/66 — it is the only heading on any of those nine cards, so each import list is a titleless table under a breadcrumb).
- **uppercase-arabic (1)** — `payment/authorizenet.blade.php:78` (`text-uppercase` on the pay button; `ar.json` maps `pay` → `الدفع`, so the transform does nothing in Arabic — the only case transform in all 52 files).

**What a merchant sees change:** nine import lists get titles, Wave-1 tables, a real empty state and a filtered-to-nothing message in Arabic; dependent selects say they are loading; the plan payment page stops being a white slab in dark mode.

**Scope note carried from the audit:** `payment/authorizenet.blade.php` and `payment/nmi-payment.blade.php` are SaaS plan/invoice payment (`route('plan.pay.with.nmi')`, `$plan->price`), i.e. Phase 06 adjacent; the other eight `payment/` files are storefront checkout handoffs, Phase 03 adjacent. Five of the six payment findings sit in the two plan-payment files. **Defer the whole `resources/views/country/` cluster to Phase 06** — six of its eight findings were refuted on operator-gating or reachability. **Also fix while in the file:** `webhook/create.blade.php:55` and `webhook/edit.blade.php:57` call `new Choices(document.getElementById('choices-text-remove-button'), …)` on an element that exists in neither file, so the script throws on every modal open; `woocommerce/product.blade.php:124-148` sets `columnDefs` target 1 three times for a five-column table; `country/index.blade.php:189-190` ships bare `<th>Name</th>`/`<th>Action</th>` with no `__()` while the sibling tabs translate theirs.

### WAVE-8 — Settings: AppSetting, theme customiser, menu builder, language, email templates (19 findings)

The `setting/` directory itself — 34 of the area's 52 files — is **clean on all seven detectors**: every panel on `ss-card`, `ss-card__title`, `ss-table`, `ss-field`, `x-ss.switch`, `x-ss.status-badge`, `x-ss.secret-field`; three tables on `.ss-table` inside `.ss-table-wrap`; all three using `@forelse` + `<x-ss.empty>`; and `setting/index.blade.php:384-409` already AJAX-loads each panel with an `.ss-skeleton`, an `aria-busy` toggle and named error paths for 419 and malformed responses. It is the pattern the other five directories should be pulled toward.

- **type-scale (5)** — `AppSetting/index.blade.php:134` (**`.card .card-header h5` is `font-size: 16px; font-weight: 400` at `public/assets/css/style.css:20169-20175`**, overriding the base `h1-h6 { font-weight: 600 }`, against `.ss-card__title` at 18px semibold — so all seven panel titles on `/store-setting` (134, 204, 241, 306, 428, 707, 758) render two steps below the section step **at body weight**, and `AppSetting/mobile_content.blade.php` repeats the bare `<h5>` nine more times at 100/128/163/199/258/571/632/952/962. No file in `AppSetting/` uses `ss-card__title`); `theme_customize/customize.blade.php:50` (`<h2 class="h3">` duplicates the 24px page step `layouts/app.blade.php:577` already emitted; same line at `order.blade.php:15` and `pages.blade.php:15`); `theme_customize/customize.blade.php:113` (`.h5` 16px wins over `.h4`, while three siblings at 58/74/97 render at 20px — four heading sizes on one screen); `theme_customize/index.blade.php:30` (the theme name, the card's only identifying text, at 16px — level with the buttons beside it); `menu/edit.blade.php:400` (`<h4>` "Menu Structure" against its peer `<h5>` "Add Menu Items" at 122. **The "third bare `<h5>` at 379" is withdrawn — 2026-12-06:** it is inside the `@if ($menu == '')` branch opened at 378, which can never be true, so it renders on no request. The live mismatch is two headings, not three; see the §6 addendum).
- **icon-coherence (5)** — `theme_customize/customize-script.blade.php:39` (**24 FontAwesome classes, 16 `fab` + 8 `fas`, at 38–45 in a partial `@include`d at `customize.blade.php:651`** — so it reaches the customiser for every page of every theme, while the menu builder's picker one directory away at `menu/script.blade.php:468-477` offers 8 Tabler entries); `AppSetting/index.blade.php:325` (`fab fa-google fs-3` — `.fs-3` is `calc(1.275rem + 0.3vw)`, ≈24.7px at 1440, beside a 14px form label, so a brand logo is the largest thing in the SEO panel; the same page mixes Tabler at 218/255/394, FA Brands at 325/338 and FA Regular at 565/597); `theme_customize/customize.blade.php:471` (`fas fa-icons` as the trigger for the icon picker, in a file with ten Tabler icons); `theme_customize/order.blade.php:63` (an inline Feather `feather-move` SVG — a third family in one directory); `AppSetting/mobile_content.blade.php:112` (`far fa-copy` mixed with `fas` at 525/533/908/915, for the same download and delete verbs that are Tabler strokes in `menu/action.blade.php:5-13` and `setting/webhook_setting.blade.php:60-70`).
- **missing-states (5)** — `theme_customize/index.blade.php:19` (every folder filtered through `@if (!in_array($folder, $addons)) @continue` at 20, with no `@forelse`, no `<x-ss.empty>` and no `<x-ss.filter-summary>`, so a merchant whose plan activates no theme addon gets a bare white card — the one screen in the area where a filter really can hide everything); `menu/edit.blade.php:409` (`@if (count($menuItems) > 0)` with no `@else`, so the `.dd` container and `ol.dd-list` never render and the drag-and-drop builder has no drop target — and a menu is created empty, so this is the default first render. **Scope note:** `menu/script.blade.php:153-158` does build the container when `#nestable` is absent, so the defect is confined to that first render); `email_templates/index.blade.php:69` (a header row over nothing, while all three sibling tables in `setting/` use `@forelse` + `<x-ss.empty>` at `webhook_setting:82`, `pixel_field_setting:73`, `currency_setting:247`); `language/index.blade.php:115` (the Labels form — one text input per translation key, hundreds on the General module — submits with no disabled or `aria-busy` state, inviting a second click on the largest write in the area; `.ss-btn[aria-busy="true"]` exists at `store-syria-ds.css:878`; the Messages form at 187 is identical, and none of the file's nine `@foreach` loops has an empty state); `theme_customize/order.blade.php:78` (drag-to-reorder with no submitting state, and `@foreach (explode(',', $orders) …)` at 57 yields exactly one blank `<li>` when `$orders` is empty).
- **offbrand-colour (2)** — `theme_customize/customize.blade.php:41` (`#e9ecef` on `[data-repeater-item]`, the frame around every repeater block, rendered at 279/332/586 and cloned at runtime by repeater.js, with the same value on `.choose-files img` at 33 framing every uploaded image; the dark card surface is `--bs-card-bg: #292A33`, so these are near-white lines on a dark card, and `--ss-border` exists for it); `AppSetting/index.blade.php:40` (a five-value grey ramp `!important` for the CodeMirror editor — `#111` here, `#eee`/`#333` at 41–42, `#0d0d0d` at 56, `#777` at 61 — frozen in both themes. A dark editor is intended (`material-darker.min.css` at 32); the defect is that it is hard-coded rather than tokenised. The `direction: ltr` / `text-align: left` / `border-right` at 47/48/57 are correct for code and excluded — low).
- **table-not-wrapped (1)** — row 11 of §2.
- **rtl-physical (1)** — `public/assets/css/menu.css:123` (`right: 20px` on `.nest-menu-content .show-item-details`, the chevron that expands a menu item's settings, resolving against `.dd-item { position: relative }` at 47–49, with no override in `style-rtl.css`, `rtl-style-dark.css` or `rtl-custom.css` — so in Arabic it lands on the item name. This is in the genuinely first-party `.nest-menu-*` block at 70+; the `border-left` at 117 is dead because `--bb-border-width` is defined nowhere in the repository).
- **uppercase-arabic: zero** across all 52 files (no `text-uppercase`, no `text-transform`), and the one uppercase rule reaching the area's rendered markup already has an RTL reset.

**What a merchant sees change:** the biggest settings screen gets panel titles that read as headings; the theme customiser stops offering a second icon family and stops outlining every block in near-white on dark; the Themes screen distinguishes "no themes" from "your plan hid them"; the menu builder shows a drop target on a new menu.

**Two structural defects in the same files, not design rows:** `email_templates/index.blade.php` opens `@if`/`@elseif` at 61–63 and closes with `@endcan` at 65, and its `@can('On-Off Email Template')` guard at 15 is always false in this codebase (Laratrust, `permissions_as_gates => false`), so the toggle never renders while the `<th>` still announces an On/Off column. `theme_customize/index.blade.php:59-67` ships a search handler bound to `#theme-search` / `#theme-list .theme-item` / `.theme-card-lable` — none of which exists in the view (its cards are `.business-view-card`) — copied from `plans/create.blade.php:293`: filter machinery wired to nothing, and no empty state. `menu/script.blade.php:253` targets `.menu-item-bar`, an element rendered nowhere, so renaming a custom link silently updates nothing. ~~`theme_customize/order.blade.php:89` loads jquery-ui from a vendor demo host~~ — **CLOSED, verified 2026-12-06.** Phase 03 M4-9 replaced it with the local copy that already ships at `public/js/jquery-ui.min.js`; the view now loads `asset('js/jquery-ui.min.js')` and carries a comment recording what it used to do. Cited by line here, and the line had drifted to the comment rather than the load — which is why the convention is to cite the symbol. Confirmed by censusing `(?:src|href)="https?://` across all 683 first-party Blade views: **no view references any `*.demo.*` or `demo.workdo.io` host.** `language/index.blade.php:68` and `email_templates/show.blade.php:19/26` force-uppercase language names with no `__()`, so the Arabic admin's language rail reads "ARABIC", "ENGLISH" in Latin caps. The 17 `text-right`/`pull-right` sites in the area are dead classes in Bootstrap 5 — not RTL defects, but a real layout defect in both languages (the nine placeholder tokens on `email_templates/show.blade.php:67-83` run together with their labels, and `menu/edit` carries **seven** `pull-right` "Add to Menu" buttons, of which **four** are on the live path — 154, 191, 230, 263 — and those four are inside `@permission('Create Menu')`, so an edit-only merchant sees **zero**; the three at 296, 335, 368 and the `text-right` at 392 are inside dead branches, so the repair is four buttons, not five or seven. Re-measured 2026-12-06).

### WAVE-9 — Staff, roles and auth (15 findings, 5 auth screens + 7 merchant surfaces)

- **missing-states (5)** — `auth/register.blade.php:93` (registration creates a tenant owner **and** a store with no disabled or busy state, while `auth/login.blade.php:117` already does `$(".login_button").attr("disabled", true)` — the pattern exists and was applied to one of six auth screens; same absence at `auth/forgot-password:73`, `auth/reset-password:81`, `auth/verify-email:63`, and none of these is an `ss-btn`); `users/user_info.blade.php:196` (the only loader call is a `fadeOut` inside `success`, and the `$.ajax` block has **no** `error` callback, so a transport failure on the store-level or per-user login switches at 101 and 149 leaves the switch showing a state the server never stored — a security-relevant misreport); `users/index.blade.php:41` (bare `@foreach`, no `<x-ss.empty>`; `ss-empty`/`ss-skeleton` appear zero times across `users/`, `roles/`, `profile/`, `auth/`); `roles/create.blade.php:165` (the heaviest modal in the area — ~200 permission checkboxes — with no loading treatment while it fetches and no submitting state when it posts; same bare submit at `roles/edit:144`, `users/create:45`, `users/edit:35`, `users/reset:40`, i.e. **5 of the 5 modal forms**, and the two `roles/` ones are still on `btn btn-primary btn-badge` rather than `ss-btn`); `profile/partials/delete-user-form.blade.php:14` (every state on the three Breeze profile partials is Alpine-driven and **Alpine never executes** — no `@vite` in any view, no `public/build`, no script tag in either layout, and `public/js/app.js` which does contain it is referenced by no view — so Delete Account does nothing and the "Saved." confirmations at `update-password-form:39` and `update-profile-information-form:55` never appear, on the registered route `profile.edit` at `routes/web.php:449`).
- **icon-coherence (3)** — `users/action.blade.php:74` (`ti ti-adjustments`, a settings glyph, for Reset Password, while the grid view uses `ti ti-key` for the identical route at `users/index.blade.php:119` — and the two views are a one-click toggle at `users/index:20` / `users/list:18`); `users/action.blade.php:84` (**`ti ti-road-sign` for both Login Disable (84) and Login Enable (91)** — two opposite actions identical in shape, differing only by button tint, repeated at `users/index.blade.php:154/160/166`; `ti-login`, `ti-logout` and `ti-lock` exist); `users/user_info.blade.php:39` (one `ti ti-users` for all six tiles — Total/Active/Disable Store at 39/47/54 and Total/Active/Disable Users at 116/123/129 — told apart only by `text-warning`/`text-primary`/`text-danger`).
- **type-scale (3)** — `auth/login.blade.php:26` (`<h2 class="mb-2 h3 f-w-600>`, byte-identical at `register:35`, `reset-password:27`, `forgot-password:30`: `.h3` is fluid `calc(1.275rem + 0.3vw)` below 1200px, so the heading shrinks to ≈21.6px at phone width where `--ss-type-page` is a fixed 1.5rem; `guest.blade.php` yields `page-title` only into `<title>`, so nothing on these headings opts into the scale); `users/profile.blade.php:95` (`<h4>Picture</h4>` nested **inside** the card whose header is `<h5>Personal Info</h5>` at 87 — the sub-heading renders 25% larger than the section containing it, on the profile every merchant and the operator lands on); `users/index.blade.php:208` (`.h4` staff name beside the `.h6` Create tile at 227 — a 33% step between peers, with `--ss-type-section` unused between them; the in-file comment records both utilities were kept deliberately, so low).
- **table-not-wrapped (2)** — rows 5–6 of §2. The single most actionable pair in this wave: these are the **only** two `<table>` elements in the area that bypass `components/datatable.blade.php`, and between them they are the whole role-permission UI.
- **offbrand-colour (1)** — `public/css/custom.css:4352` (`background-color: rgb(16, 183, 127)` — pre-rebrand host green, hue 158 — on `.text-border-bottom`, the 3rem rule directly under every auth heading: `auth/login:27`, `register:36`, `reset-password:28`, `forgot-password:31`. Sole definition across every loaded sheet, and `custom.css` is linked at `guest.blade.php:234`, so **the first branded pixel a merchant ever sees is the wrong brand**).
- **uppercase-arabic (1)** — `roles/edit.blade.php:39` (`text-capitalize` doing real work: the PHP lowercases each matrix row label at 66 via `strtolower($parts[1] ?? $parts[0])` and relies on the class to case it back, so the English matrix reads "Order / Product / Coupon" and the Arabic matrix renders bare lowercase. Six sites, three screens: `roles/edit` 26 + 39, `roles/create` 24 + 36, `users/user_info` 72 + 89. Literal `text-uppercase` is **zero** across all 23 files).

**What a merchant sees change:** the auth divider turns brand blue; Register cannot be double-submitted; the role permission matrix looks like every other table; enable and disable stop sharing one glyph; the staff grid says when it is empty.

**Also measured:** the dark-mode reCAPTCHA `<style>` blocks at `auth/login:16-22`, `register:20-26`, `reset-password:17-23`, `verify-email:18-24` sit outside any `@section`, so a child template discards them — the correction has never rendered. `auth/login.blade.php:41` and `auth/register.blade.php:47/52/57` use `:value="old(…)"` on plain `<input>` elements, so the attribute is emitted literally and `old()` repopulation does not work after a validation failure. `auth/register.blade.php:47` and :52 both emit `id="name"` with both labels pointing at it. `roles/create.blade.php:36` admits `'Finance'` where `roles/edit.blade.php:38` does not, so a role created with Finance permissions cannot have them edited. `f-w-600` is **not** dead — `style.css:14377` defines it and the guest layout loads that sheet.

### WAVE-10 — Products (12 findings, 7 surfaces, the heaviest merchant forms)

- **icon-coherence (5)** — `wishlist/action.blade.php:6` (three icon constructions in one three-button row, per row of the wishlist DataTable via `app/DataTables/WishlistDataTable.php:37`: FA font glyph at 6, raw inline FA path with `viewBox="0 0 448 512"` at 14, `ti ti-trash` at 23 — and `ti-send`, `ti-mail`, `ti-brand-whatsapp`, `ti-trash` all exist in the bundled font); `product/list.blade.php:61` (**`feather icon-more-vertical`** — the kebab on every product card, opening a menu of `ti ti-pencil` (66) and `ti ti-trash` (76). `feather.css` is loaded at `layouts/app.blade.php:151` so it really paints; `ti-dots-vertical` exists. This is the same glyph that was already fixed in staff and in customers — see §5); `attribute_option/index.blade.php:110` (`ti ti-arrows-maximize` as the drag-to-reorder handle, which reads "expand to fullscreen"; `ti-grip-vertical` and `ti-arrows-sort` exist, and the `data-feather="move"` on the same element is inert because `feather.replace()` runs only at `setting/index.blade.php:674` and `partision/footerlink.blade.php:120`); `product/edit.blade.php:443` and `product/create.blade.php:394` (`fas fa-trash-alt` in the Dropzone preview template — so it repeats per uploaded file — beside `ti ti-trash` at `edit` 483/764/789/1592 and `create` 542: one action, two drawings).
- **missing-states (3)** — `product/list.blade.php:38` (`@isset` at 38 / `@endisset` at 150 with no `@else`, so the grid view of the product list has **no empty state at all** — the only fallback is the `@permission('Create Product')`-gated tile at 151–161, and the view includes no filter bar while `product/index.blade.php:51` includes `product.partials.filters`, so the two views of one list disagree about whether filtering exists. The DataTable sibling has the full treatment via `ProductDataTable.php:384` → `buildDataTable('product-table', …)` → `ti-package` / "No products yet"); `product/edit.blade.php:1096` (the whole variant grid replaced with no loading and no error treatment — **zero** loader-show calls in the file against eight `fadeOut` at 1011/1095/1121/1144/1420/1455/1481/1529, and neither `attribute_option_data()` nor `update_attribute()` has an `error:` handler, though the file has 10 `$.ajax` calls and 5 handlers elsewhere); `product/create.blade.php:873` (same on the create form: `update_attribute()` at 861–883 has no `error:` handler and is called from change handlers at 893/913/920 that never show the loader; the loader is shown only at 1088 and 1169, both save paths, against nine `fadeOut` calls — the file's own comment at 1081–1086 records the condition).
- **type-scale (3)** — `product/edit.blade.php:237`, `product/create.blade.php:194`, `product/show.blade.php:148` (`<h4>Product Stock</h4>` outranking every peer section on all three screens: `edit`'s siblings are `<h5>` at 100/327/387/711/731, `create`'s at 49/287/346/499/519, `show`'s at 36/244/345/364 — so the editor and the read-only view of the same product disagree with themselves and with each other, and none of the nine carries `--ss-type-section`).
- **table-not-wrapped (1)** — `product/sku_combinations_edit.blade.php:3`, excluded from §2 as a dead view (verified today: zero references outside `vendor/`).
- **rtl-physical: zero** across 34 files, and the zero is earned rather than asserted: all 10 `style=` attributes in the area were read and all are direction-neutral; zero Bootstrap-4 physical classes; and the one class name that could hide a physical property, `.card-header-right`, is correctly mirrored (`custom.css:3851` `right: 16px` / `rtl-custom.css:3863` `left: 16px`).
- **offbrand-colour: zero live.** All 17 hex/rgb literals in the area sit inside Blade comments documenting measured contrast ratios (`attribute_combinations.blade.php:212-215` and its two copies, `attribute_option/create.blade.php:13`, `edit.blade.php:13`). No `style=` attribute in the area sets a colour.

**What a merchant sees change:** the product grid says when it is empty; the variant grid shows it is loading and says when it failed; one trash can on the editor; a kebab that matches its own menu.

**Also measured:** `product/list.blade.php:44` opens a stray `<td>` (closed at 51) inside a `<div>` with no table anywhere. `wishlist/create.blade.php:1` posts to `review.store` and `wishlist/edit.blade.php:1` to `review.update`, collecting `rating_no` — both views are dead (empty controller stubs), which is why both their findings were refuted, but the copy-paste is a latent functional defect. `product/show.blade.php:143` renders live-looking `Form::number('sale_price', …)` inputs on a read-only screen and relies on a JS lock.

### WAVE-11 — Catalogue: category, coupon, tag, testimonial, FAQ, flash-sale, brand, label, product-question (10 findings, 10 list screens + 10 modals)

- **icon-coherence (5)** — `faq/edit.blade.php:36` (**`la la-trash-o` — Line Awesome, a family loaded nowhere in the application**, verified: no stylesheet defines `.la-trash-o` or a generic `.la`, so the merchant sees no glyph at all beside the word Delete, on every answer row. Both branches must change: 36 is the `@foreach` branch, 58 the `@else`, and the same file uses `ti ti-plus` at 71 — so one repeater's add and delete controls come from two families, one of which draws nothing); `product-question/action.blade.php:5` (`fas fa-share` beside `ti ti-trash` at 11, per row via `ProductQuestionDataTable.php:28` — the only one of the area's nine action partials that is not uniformly Tabler, and `fa-share` means share while the button's own aria-label says Reply); `category/create.blade.php:55` (+ `category/edit.blade.php:54`, `fas fa-robot` in a modal whose only other icons are `ti ti-upload` at 83 and 104); `coupon/create.blade.php:8` (+ `coupon/edit.blade.php:6`, same clash, nine screen-rows above a Tabler button); `coupon/create.blade.php:119` (+ `coupon/edit.blade.php:87`, **`ti ti-history` — a revert glyph — on the icon-only button that generates a fresh random coupon code**: the handler at `coupon/index.blade.php:79-88` builds a random 10-character string, there is no revert behaviour anywhere near it, and because the button is icon-only the glyph is the whole message).
- **missing-states (3)** — `product_brand/index.blade.php:87` (**note the path correction in §1.1**: four row-toggle handlers across three screens — `product_brand/index` 87 (status) and 112 (is_popular), `product_label/index:64`, `flash-sale/index` 52 and 60 — all POST a write with no in-flight treatment, so the switch snaps to its new position and the only feedback is a later toast: on a slow or failed request the control lies about the stored value and invites a second flip); `testimonial/index.blade.php:51` (choosing a Category silently replaces the whole Product dropdown over the network; the ajax block at 45–64 has no `beforeSend`, and `grep` for `fadeIn|beforeSend` across the whole area returns zero); `flash-sale/create.blade.php:139` (+ `edit.blade.php:249`: picking a condition option empties and rebuilds two adjacent selects and re-runs `new Choices(…)` at 222 with no loading treatment).
- **offbrand-colour (1)** — `product_brand/create.blade.php:7` (`style="color: red; display: none;"` on the validation message, bypassing `--ss-danger`, which deliberately inverts between themes: `var(--ss-red-700)` light at `store-syria-ds.css:425`, `#f3a9a4` dark at :584. **Correction:** it is not the only inline `style=` in the area — `attribute_option/index.blade.php:149` has `style="margin:0"` — it is the only one carrying a colour).
- **type-scale (1)** — `flash-sale/create.blade.php:42` (+ `edit.blade.php:39`: a bare `<small>` taking the browser's relative `smaller` where `category/create.blade.php:73` and `category/edit.blade.php:75` already ship the correct `<small class="ss-field__hint d-block">`; `custom.css:4727` gives `.modal-content small` a dark-theme colour and no size, so nothing recovers the scale).
- **table-not-wrapped: zero** (all ten lists through `<x-datatable>`). **uppercase-arabic: zero** (no `text-uppercase`/`text-transform` in 37 files). **rtl-physical: zero** — and this is where the audit avoided eleven false positives: the `mr-2` ×8 and `ml-auto` ×3 in `flash-sale/create` (74/87/92) and `flash-sale/edit` (82/136/155/162/166/171/191/199/204) are Bootstrap 4 names that match **no** rule in any stylesheet under `public/` (`.mr-2` → 0 occurrences, `.ms-2` → 7, `.me-2` → 9), so they cannot mirror wrong. Dead code worth deleting, not an RTL defect.

**What a merchant sees change:** a Delete control in the FAQ editor that actually has an icon; one family across the catalogue modals; a coupon-generate button whose glyph means generate; row toggles that show they are saving.

**Out-of-path but measured, worth a ledger row:** five of the area's DataTable classes set `'addClass' => 'text-capitalize'` on a column — `CategoryDataTable.php:133`, `FlashSaleDataTable.php:58`, `ProductBrandDataTable.php:95`, `ProductLabelDataTable.php:73`, `ProductQuestionDataTable.php:104` — the same unicameral no-op as uppercase, giving those five columns different visual weight in the two languages. And the widest loading-state gap touching this area is not in a Blade file at all: `public/js/custom.js:35-70` shows the ajax-popup modal only inside `success`, and `public/js/loader.js:111-113` explicitly fades the loader **out** on `a[data-ajax-popup="true"]` click, so every Add/Edit button in the admin produces zero feedback until the whole form appears.

### WAVE-12 — Reports, with the two `ss/` components that carry its gaps (12 findings, 6 AJAX report screens + 10 chart screens)

The reports area's loading and error gaps live in two shared design-system components, so the two `components/ss/` rows belong in this wave and not with the rest of the components directory.

- **missing-states (6)** — `reports/stock_report.blade.php:311` (a hand-written `language` block on all three tabs — 311, 374, 437 — supplying `emptyTable` and leaving `zeroRecords` **unset**; `zeroRecords` appears nowhere in `resources/`, there is no `$.fn.dataTable.defaults`, so a filter that matches nothing falls through to DataTables' built-in English "No matching records found". These three are the only hand-written `.DataTable(` calls in the area; `dataTableEmptyState()` supplies both keys with per-list icons, titles and hints, plus a separate `ti-zoom-cancel` for the filtered case); `reports/order_report.blade.php:219` (the chart-fetch `error:` handler fades out an element that is already hidden, so the merchant clicks a period, nothing moves, and the **previous period's figures stay on screen looking current** — six screens: `order_report:219`, `bar_chart_order_report:232`, `sale_by_brand:156`, `sale_by_category:140`, `sale_by_product:143`, `index:70`; the export path on the same six files does toast, e.g. `order_report:330-339`); `reports/order_report.blade.php:73` (no loading treatment on any of the six AJAX report bodies: the only instrument is `fadeOut()` on `#loader`, which `layouts/app.blade.php:664` renders `style="display: none;"` and nothing on these paths ever shows — `public/js/loader.js` holds the only `fadeIn` calls, is not loaded by this layout, and binds submit/`.export-btn`/beforeunload anyway. All six files already carry an in-repo comment stating this premise, so it is documented and unfixed, and `.ss-skeleton` exists at `store-syria-ds.css:1575`); `reports/sale_by_product.blade.php:145` (`console.error` as the only diagnosis — same handler as the row above, one edit, two rows — low); `components/ss/report-filter.blade.php:76` (Generate, and each period chip at 60, fire a refetch with no busy state on the control and no loading treatment on the region. **Six callers, not the four its docblock names**: `reports/index:29`, `sale_by_product:41`, `sale_by_category:41`, `sale_by_brand:42`, `order_report:48`, `bar_chart_order_report:48`. The screens' own handlers toggle `prop('disabled')` only on whether the date field is filled — `sale_by_category:290/295/298` — never on a request in flight); `components/ss/bar-chart.blade.php:211` (**one `<x-ss.empty>` serves three different situations** — a genuinely empty period, a series the controller never passed, and a series the component could not read, because the error branch at 172–177 collapses an unreadable series into `$ssCount = 0` and `$ssCount = min(count($labels), count($values))` at 113 does the same for an absent one. So a failure is shown to the merchant as a positive claim about their business: that there were no sales. 10 chart screens; latent today because `order_category_chart:53` and `order_brand_chart:53` now pass `$netSeries`, which is the honest caveat the finding itself states).
- **toolbar gap, re-labelled from `table-not-wrapped` (1)** — `reports/stock_report.blade.php:261` (the three tables at 261/320/383 are inside `.ss-dt-card-body` but bypass `buildDataTable()`, so they are the only merchant tables in the area with no "Choose columns" (`ss-colvis`/`ti-columns`), no row-density toggle (`ss-density`/`ti-line-height`), no `stateSave` and no `init`-set aria-labels — a merchant who narrows columns on `/product` finds the controls gone on `/stock-reports`, while `reports/downloadable_product_report.blade.php:18` goes through `<x-datatable>` and gets all of it).
- **icon-coherence (2)** — `reports/sale_by_brand.blade.php:64` (`ti ti-refresh` labelled "Reset" here, at `sale_by_category:63` and at `sale_by_product:63`, while the same glyph is labelled "Reload" on `stock_report:292` and in all 68 merchant tables via `buildDataTable()`, which pairs `ti-arrow-back-up` with Reset: across all 23 `ti-refresh` uses in `resources/views`, only these three give it the Reset verb); `reports/order_country_Report.blade.php:135` (`flagType: 'emoji'` — the only `flagType` in all of `resources/`, and svgMap's own default is `'image'`. **Two corrections:** no repository directive forbids emoji, so this stands as internal inconsistency only, and the `'image'` alternative pulls flags from `https://cdn.jsdelivr.net/gh/hjnilsson/country-flags/…` — a **new external host on a merchant page in a repo that ratchets hosts in CI**. Local flag assets or dropping the flag are the egress-free options. The map is `aria-hidden="true"` and the emoji goes into svgMap's tooltip, so this is sighted-only decoration on a decorative element).
- **offbrand-colour (1)** — `reports/order_country_Report.blade.php:134` (`colorMax: '#19c8c7'` with `colorMin: '#a2eeed'` at 133 — recomputed hues 179.7° and 179.2°, against the logo cyan `--ss-cyan-600: #0eafd2` at 190.7° and brand blue `#335DA8` at 218.5°, so neither is any token; `--ss-chart-series-1/-2` exist at `store-syria-ds.css:406-407`. Confirmed live, not dead: `svgMap.min.js` and `.css` both exist and `#map` is rendered at 81).
- **type-scale (1)** — `reports/stock_report.blade.php:169` (three card headings at 169/200/229 render 16px against the 18px `.ss-card__title` on every sibling report card. **Mechanism correction that changes the edit:** the winning rule is `.card .card-header h5 { font-size: 16px; font-weight: 400 }` at `public/assets/css/style.css:20169-20175`, specificity (0,2,1) — not the base `h5` rule — so a fix written as `.state-set { font-size: var(--ss-type-section) }` at (0,1,0) would silently not apply. And `.state-set` is not undefined: the file styles it in both `@push('css')` branches at 65–67 and 110–112, inside `@media (max-width: 575px)`; it simply sets no font-size. The defect is present in **both** themes).
- **rtl-physical (1)** — `reports/stock_report.blade.php:32` (`padding-right: 0` at 32 and `padding-left: 0` at 35, inside the `ar || he` branch opened at 19, with **no counterpart** in the `@else` at 71–114 — so the same screen is laid out differently for the two languages. The verifier checked the obvious escape hatch: `div[class^="col-"]` appears in no stylesheet, so nothing supplies an LTR equivalent. It also **understates** scope — the selector matches all three `dom` rows on all three tabs, not just the toolbars).
- **uppercase-arabic: zero** across all 24 files and the five `components/ss/` components they render through. **Emoji in Blade text: zero** (full codepoint scan; the one finding is a runtime config flag).

**What a merchant sees change:** a report that fails says so instead of leaving last period's numbers on screen; period changes show they are loading; the stock tabs get the house toolbar and a filtered-to-nothing message in Arabic; the country map stops being teal.

**Route slugs in this area are wrong in four findings** — anyone verifying in a browser will 404. `/country-order-reports` is `order-country-reports` (`routes/web.php:1125`); `/product-order-reports` is `/product-order-sale-reports` (:1111, and the slug quoted at :1112 is the JSON chart endpoint, not a screen — same trap for `Brand-order-sale-reports` :1119 and `category-order-sale-reports` :1114); the comparison screens are `/Status-reports` (:1124, capital S) and `/top-all-reports` (:1123). Only `/stock-reports` (:1108) was quoted correctly. **Dead code to delete in the same pass:** six hard-coded ApexCharts palettes that never paint, because `.myChart`, `.traffic-chart` and `.radialbar-charts` exist nowhere else in the tree, so every constructor gets `null` and throws (`bar_chart_order_report:107/180/186/193/215`, `order_report:116/188`, `sale_by_brand:130`, `sale_by_category:128`, `sale_by_product:129`), plus two unused inline SVGs with `fill="#10B77F"` at `order_product_chart:6-7`. The three `*_action.blade.php` files are byte-identical (md5 `4276c147f7532e94d0fd2a079ec0eaba`), so any fix lands three times.

### WAVE-13 — Components remainder (6 findings, 3 surfaces) — recommend deferral

The `components/ss/` directory (26 files) is the cleanest code in the audit's reach: Tabler-only, logical properties throughout, zero hard-coded colour, every heading on a `.ss-*` class. All six remaining findings sit in the 21 non-`ss` components, and all six are on surfaces outside Phase 02/2.5 merchant experience.

- **uppercase-arabic (3)** — `components/primary-button.blade.php:1`, `danger-button.blade.php:1`, `secondary-button.blade.php:1`. These are **live, not inert**, and that is the one cross-cutting fact worth carrying out of this wave: `CLAUDE.md` says the Tailwind toolchain is installed and never loaded (true — zero `@vite`, no `public/build`), but the vendored theme ships its own Tailwind-named utility layer, so a subset of those class names resolves. Measured: `uppercase`, `text-xs`, `text-sm`, `text-base`, `text-lg`, `text-xl`, `bg-red-600`, `bg-gray-800`, `text-white`, `font-semibold`, `px-4`, `py-2` are **defined**; `text-red-600`, `text-gray-700`, `tracking-widest`, `inline-flex`, `items-center`, `rounded-md`, `border-l-4`, `text-blue-500`, `h-6`, `w-6` are **absent**. `.uppercase { text-transform: uppercase !important }` sits at `public/assets/css/style.css:15168` and byte-identically at `style-rtl.css:15131`, so Arabic gets no reset, and `.text-xs { font-size: 0.625rem !important }` at `style.css:15108` makes these 10px all-caps labels. Nothing in `store-syria-ds.css` or `custom.css` redefines either. Surfaces: `/profile/edit` (3 call sites — `update-profile-information-form:51`, `update-password-form:35`, `delete-user-form:12/45/49`) and `/confirm-password` (`auth/confirm-password:20`). `/profile/edit` is registered at `routes/web.php:449` but linked only from `layouts/navigation.blade.php`, which nothing extends or includes.
- **type-scale (2)** — `components/dashboard-card.blade.php:15` (`<h3 class="h3 m-0">` headline number taking the vendored `.h3`; fixed at 1.5rem ≥1200px, fluid below) and `:14` (`<h2 class="h5 mb-0 f-w-500">` label — the level order and the size order disagree: an `h2` at 1rem above an `h3` at 1.5rem). Six tiles at `superadmin/dashboard.blade.php:23-34`; the merchant dashboard stopped using the component in P2-02, so the live surface is Super Admin (Phase 06).
- **icon-coherence (1)** — `components/dashboard-card.blade.php:10` (`{!! $icon !!}`, raw passthrough with no family contract at line 1, which is how **Lucide** got in: `superadmin/dashboard.blade.php:12-17` passes six inline `lucide-*` SVGs. `text-blue-500`, `h-6`, `w-6` resolve zero times in any loaded sheet, so the colour and sizing are inert and the Lucide stroke weight is the live part, since the paths are inline with `stroke="currentColor"`).

**One item in this wave deserves promotion out of it.** `components/auth-validation-errors.blade.php:5` and :9 style the error text with `text-red-600`, which resolves nowhere, so **validation errors on the live `auth/login`, `register`, `reset-password` and `forgot-password` routes render in ordinary body colour with no error treatment at all**. The state is present in the markup and only its colour is lost, so it fits no detector — but it is on the login path and should ride with WAVE-9.

**Out of scope, recorded so nothing is lost:** five of the 47 component files render only on the storefront or marketplace (Phase 03/06) — `product-card.blade.php` (`far fa-heart` at 18, unmirrored `right-4` at 14, `text-lg` heading at 25), `search-popup.blade.php` (`fas fa-times` at 7, `fas fa-search` at 14), `product-card-button.blade.php`, `blog-card.blade.php` (a single `@props` line that renders nothing), `header-button.blade.php`. FontAwesome appears in this directory **only** on those storefront files; no merchant-reaching component mixes icon families. Five further files are unreachable because `layouts/navigation.blade.php` is included by nothing: `application-logo`, `dropdown`, `dropdown-link`, `nav-link`, `responsive-nav-link`.

---

## 4. The icon decision

Repo-wide census as given: **Tabler 539 uses, FontAwesome 211, Feather 95, with 41 files mixing families.** Four families are loaded on every merchant page — `resources/views/layouts/app.blade.php:150` (tabler-icons.min.css), :151 (feather.css), :152 (fontawesome.css), :153 (material.css) — and `resources/views/partision/head.blade.php:40-43` repeats all four for `layouts/main.blade.php`. **That loader block is the structural reason the mix is possible:** nothing makes an off-house family unavailable, so any view can reach for one and no build step objects. A fifth family is referenced and *not* loaded: Line Awesome at `resources/views/faq/edit.blade.php:36` and :58, which is why those two sites paint nothing.

### Cost of converging on Tabler, per area

Counted as first-party files that would have to change, in the ten audited areas only.

| Area | Files to touch | Sites |
|---|---|---|
| shell | 4 views + 2 loader blocks + `app/Services/MerchantQuickActions.php` | `cookie_consent:143`; `menu-tree:71`; `header:252/259/300/393` + `183-188`; `command-palette:165/192/207` + `132`; `MerchantQuickActions.php:72/81/93/102`; the loader lines at `app.blade.php:150-153` and `head.blade.php:40-43` |
| catalogue | 6 | `faq/edit:36,58`; `product-question/action:5`; `category/create:55`; `category/edit:54`; `coupon/create:8`; `coupon/edit:6` |
| customers | 6 | `store/user-create:6,14`; `store/create:19,29`; `store/edit:6,13`; `store/plan:35`; `store/view-storelinks:27`; `customer/timeline` (14 inline SVGs) |
| products | 5 | `wishlist/action:6,14`; `product/list:61`; `attribute_option/index:110`; `product/edit:443`; `product/create:394` |
| settings | 5 | `customize-script:38-45` (24 classes); `customize:471`; `theme_customize/order:63`; `AppSetting/index:325,338,565,597`; `AppSetting/mobile_content:112,525,533,908,915` |
| orders | 3 | `cart/action:6,13`; `cart/product:5`; `order/view:110,116,126,137,147,181` |
| commerce-cfg | 2 | `shipping/create:8`; `shipping/edit:6` — the only two non-Tabler icons in 52 files |
| components | 1 merchant-reaching | `dashboard-card:10` (contract only; the Lucide glyphs are at `superadmin/dashboard:12-17`, Phase 06) |
| reports | **0** | Tabler-only: 32 `ti ti-*`, zero FontAwesome, Feather, Bootstrap Icons or Material across 24 files |
| staff | **0** | Tabler-only in markup; the last Feather went in P2.5-WAVE-4b |
| **total** | **34 Blade views + 1 PHP service** | |

### What the directive's "NOT blindly" rule costs, concretely

**A family sweep fixes none of these seven, and would freeze each of them in the house family.** They are semantic defects, and each needs a glyph decision, not a class swap:

1. `resources/views/order/view.blade.php:147` and :181 — a **checkmark** for "Cancel Order" and "Return Order", distinguished from "Delivered" at 137 only by `text-danger`.
2. `resources/views/order/view.blade.php:126` — `fa-spinner`, the busy glyph, for "Shipped".
3. `resources/views/coupon/create.blade.php:119` and `coupon/edit.blade.php:87` — `ti-history` on a button that generates a random code.
4. `resources/views/attribute_option/index.blade.php:110` — `ti-arrows-maximize` as a drag handle.
5. `resources/views/users/action.blade.php:84` and `users/index.blade.php:154/160/166` — one `ti-road-sign` for both Login Enable and Login Disable.
6. `resources/views/users/action.blade.php:74` vs `users/index.blade.php:119` — `ti-adjustments` and `ti-key` for the same route in two views of the same list.
7. `resources/views/users/user_info.blade.php:39/47/54/116/123/129` — one `ti ti-users` for six different metrics, three of which count stores. **No replacement precedent exists**: `ti ti-building*` appears zero times anywhere in `resources/views/`, so choosing a store glyph is a new design decision, not a restoration of consistency.

**Three off-family sites should be deleted, not converted:** `partision/settingPopup.blade.php:10/27/43` (three Feather icons in a modal with no trigger anywhere — delete the partial and its include at `app.blade.php:669`); `attribute_option/index.blade.php:110`'s `data-feather="move"` (inert — `feather.replace()` runs only at `setting/index.blade.php:674` and `partision/footerlink.blade.php:120`); `faq/edit.blade.php:36/58` (the family is not loaded, so these paint nothing — the only question is which Tabler glyph, and the answer is `ti-trash` for consistency with the other eight action partials).

**Two sites are picker *content*, not chrome, so converging them is a data migration.** `theme_customize/customize-script.blade.php:38-45` offers 24 FontAwesome classes; whatever a merchant picks is written to the theme JSON and rendered on the **live storefront**. Changing the picker's inventory changes stored values and storefront output. Its Tabler-only counterpart already exists at `menu/script.blade.php:468-477`, so the two pickers are the decision, not the glyphs. Treat as a separate, scoped change with a migration — not part of a sweep.

**Removing a family from the loader is the only change that actually reduces page weight, and it is only safe once the last use is gone.** FontAwesome (`app.blade.php:152`) still has 211 uses repo-wide. Material (:153) has **zero** measured uses in any of the ten audited areas. Feather (:151) is down to two live font-icon sites in the audited areas — `partision/menu-tree.blade.php:71` and `product/list.blade.php:61` — plus five inline Feather-geometry SVGs (`header.blade.php:252/259/300/393`, `theme_customize/order.blade.php:63`); note `feather.min.js` is loaded at `partision/footerlink.blade.php:28` and `feather.replace()` called at :120, so the font and the JS must retire together. The remainder of the repo-wide 95 is outside the audited areas.

**One practical argument for finishing Feather first:** the same glyph, `feather icon-more-vertical`, was the card-overflow kebab in three areas. It was replaced with `ti ti-dots-vertical` in staff (`users/index.blade.php:104`) and in customers (`deliveryboy/index.blade.php:45`) — which is why two findings in §5 were refuted — and is **still live** in products (`product/list.blade.php:61`). A family does not retire area by area; it retires on its last site.

**Finally, the cost of mixing is purely visual today.** All four families load successfully on every merchant page, so no off-family glyph fails to render — except Line Awesome, which loads nowhere. The five icon-coherence findings in settings and the six in orders cost nothing but coherence; the two Line Awesome sites cost the control its icon.

---

## 4.9 Off-origin assets, censused 2026-12-06 — and why this is NOT a slice

`PHASE-06-SUPER-ADMIN-UX.md` §17 records that the admin chrome "reaches off-origin on every page"
(366–367 aborted requests per browser pass) and concludes the operator admin "is not self-contained".
Censused from source instead — `(?:src|href)="https?://` over all 683 first-party Blade views, Blade
comments stripped — and now **re-derived on every CI run rather than quoted here**
(`tests/Unit/Ui/OffOriginAssetHostCensusTest`, added 2026-12-06: the three groups below are the
test's own `CANNOT_BE_LOCAL` / `POLICY_DECISION` / `MARKETING` constants, every host a first-party
view references must appear in one of them, and a new CDN in the shared chrome therefore fails a
required gate until somebody classifies it) — that splits into three groups that want three different decisions, so **the single
finding is not actionable as one repair**:

* **Cannot be made self-contained, by design.** The payment SDKs: `js.stripe.com`,
  `checkout.razorpay.com`, `js.paystack.co` / `checkout.paystack.com`, `js.braintreegateway.com`,
  `api.ravepay.co`, `api.paymentwall.com`, `app.midtrans.com` / `app.sandbox.midtrans.com`,
  `secure.networkmerchants.com`, `www.paytr.com`, `khalti.s3.ap-south-1.amazonaws.com`. Serving these
  locally breaks them and generally breaches the providers' terms. **37 references.**
* **A policy decision, not an engineering one.** The library and font CDNs: `fonts.googleapis.com`
  (21), `cdnjs.cloudflare.com` (14), `cdn.jsdelivr.net` (5), `code.jquery.com` (5),
  `ajax.googleapis.com` (2), `unpkg.com` (3), `fonts.bunny.net` (2), `www.googletagmanager.com` (2).
  Vendoring these is a reliability and privacy improvement and an asset-pipeline change; it touches
  the shared chrome every merchant sees, which is the same scope boundary that reserves `D-25`.
* **Marketing links and logos, arguably intended.** `workdo.io` (14 references in 4 files — the
  Add-on Manager and module pages, operator-facing: three `href`s plus an `<img>` logo), plus the
  Laravel-ecosystem links in the stock welcome view.

**So the honest form of §17's note is narrower than it reads:** most of the off-origin surface cannot
be removed, the part that can is an owner-level asset-policy decision on shared chrome, and the one
genuinely indefensible instance — a vendor's **public demo site** serving executable JavaScript into an
authenticated merchant's page — was already closed by Phase 03 M4-9 and is struck through above. No
view references a demo host today.

## 5. Refuted findings

26 whole findings, listed. This is the audit's own error rate.

**settings (3)**

1. `public/assets/css/menu.css:5` — `.dd-list .dd-list { padding-left: 30px }` is **vendored-origin, not first-party**: the identical declaration is in `assets/css/jquery.nestable.min.css`, which `menu/edit.blade.php:9` loads one line *before* `menu.css` (lines 1–45 of menu.css are an unminified duplicate of it). Deleting it from menu.css is a no-op; changing it to `padding-inline-start` leaves both applying, giving 30px on each side in Arabic — worse than the defect.
2. `resources/views/theme_customize/customize.blade.php:27` — the described inversion cannot occur. The tile is already white in **both** themes (`bg-white` at `customize-script.blade.php:26`, kept by `style-dark.css:9568`), so `#f8f9fa` is a ~2% darkening; and the dark theme never sets a light foreground (`style-dark.css:75` keeps `--bs-body-color: #293240`), so there is no light glyph to lose. The real dark-mode problem on this picker is the `bg-white` in the sibling partial.
3. `public/assets/css/menu.css:12` — same vendored duplication: `border: 1px solid #ccc`, `background: #fafafa` and the `#2ea8e5` hover are all present verbatim in `jquery.nestable.min.css`, loaded earlier at equal specificity. Removing it from `menu.css` does not remove the border. (The sibling finding on `right: 20px` at :123 stands, because only `menu.css:70+` is genuinely first-party.)

**orders (5)**

4. `resources/views/order/createOrder.blade.php:270` — inside `@push('custom-styles')` (264–322), and `custom-styles` has exactly one occurrence in the first-party codebase: that push. No `@stack`, so no `.card` is forced white. Finding 13 on the same block already owns the real repair.
5. `resources/views/order/shippinglabel.blade.php:19` — a standalone document loading only Google Fonts and Bootstrap 5.0.2 (12–15); none of the sheets that declare `--theme-color` is loaded, so line 19 strips nothing, it supplies a local default. The merchant's logo renders at 214–223, and the two selectors consuming the variable (115, 119) match no element in the file.
6. `resources/views/order/createOrder.blade.php:104` — internally impossible: the file has exactly three headings (h5 at 25, h6 at 104, h6 at 145), so two levels cannot give "three sections at three sizes". Line 25 is the `card-header` (24–26) of the card whose `card-body` (27) *contains* both h6s — a correct step, not a cosmetic choice.
7. `resources/views/order/createOrder.blade.php:254` — `Form::submit()` renders `<input type="submit">`, and `public/js/loader.js:14` binds a document-level click delegate on exactly that, calling `loader.fadeIn()` at :100. `#loader` (`layouts/app.blade.php:664-666`) is `position:fixed`, full-viewport, `#0000008c`, `z-index:9999999`, no `pointer-events:none` (`public/css/loader.css:2-12`), so the merchant gets a spinner **and** the button is covered.
8. `resources/views/order/view.blade.php:707` — same mechanism, and here the markup is literally `<input type="submit" value="Create">`. The two i18n observations on the line are true and were carried forward to WAVE-5.

**products (3)**

9. `public/css/store-syria-ds.css:2262` — evidence not at the line (2262 is `border-block-start` in `.ss-panel__footer`, 2256–2264; the nearest uppercase is 32 lines away at 2294). Both "measured" comparison citations are false: the `.ss-table thead th` uppercase at 1380 and its RTL reset at 1381 sit **inside a comment block (1377–1402)** documenting a rule P2.5-WAVE-6 removed, and the `.ss-table--stack` rule is at 3501–3510, not 3474/3478. `.ss-order-preview__h` is not "the one" unreset rule — `.ss-command__grouphead` (4331–4338) is also unreset — and the remedy is backwards against the stylesheet's own recorded decision at 4627–4632: drop the transform in both languages, do not add an RTL reset.
10. `resources/views/wishlist/show.blade.php:1` — the empty state is unreachable (`WishlistController::show()` 54–64 queries `where('customer_id', $wishlist->customer_id)` from the bound row itself, so the collection always holds at least that row), and the stated trigger produces the opposite symptom: a deleted product makes `Wishlist::ProductData()` (`app/Models/Wishlist.php:99-102`, a bare `hasOne` with no null guard) throw, and `public/js/custom.js:48` shows the modal only inside `success`, so **no modal opens at all**.
11. `resources/views/wishlist/create.blade.php:38` — both views are dead: `WishlistController::create()` (32–35) and `::edit()` (72–75) are `//` stubs returning no view, `wishlist/index.blade.php:5-7`'s action-button section is empty, no `data-ajax-popup` targets either route, and the form posts to `review.store`. No merchant can double-submit a form no merchant can open.

**catalogue (1)**

12. `resources/views/category/index.blade.php:40` — **the empty state already exists and already distinguishes the two cases.** All ten catalogue DataTable classes return `buildDataTable(...)`, which sets both `emptyTable` and `zeroRecords` from `dataTableEmptyState($tableId)` — rendered markup, not a sentence, keyed on table id (`category-table` → `ti-category` / "No categories yet" / "Add a category to group your products.", and `zeroRecords` → `ti-zoom-cancel` / "Nothing matches your search or filters." / "Clear them to see everything again."), every string `__()`-wrapped and styled at `store-syria-ds.css:4849-4876` on dedicated light and dark tokens. The audit's stated method — grepping the ten view files — could never see it, because the string comes from the DataTable class. Adding `.ss-empty` to the views would render a **second** empty state beside the one already there. The only residual gap is that the DataTables empty state carries no primary CTA; that is one change inside `dataTableEmptyState()`, not ten view edits.

**shell (4)**

13. `resources/views/partision/settingPopup.blade.php:10` — `#notification-modal` is declared only here; no trigger, no `data-bs-target`, no `.modal('show')` anywhere in `resources/views`, `packages/`, `public/js` or `public/assets/js`. A merchant never sees the dialog. The honest work item is deletion.
14. `resources/views/layouts/app.blade.php:374` — `?? 'theme-3'` is unreachable: all four branches of 42–57 assign `$themeColor`, and a store with no colour takes `$themeColor = 'custom-color'` with `StoreSyriaBrand::CHROME_DEFAULT` = `#335da8`. The file's own comment at 26–41 states this. theme-3 reaches only the operator, via `getSuperAdminAllSetting()` (`helper.php:1417/1437/1460`) — Phase 06.
15. `resources/views/layouts/app.blade.php:329` — the gradient default is unreachable for the same reason (`$color` assigned at 44/47/51/54), so `custom-color.css:16/48` resolve against a real colour and a store with no theme colour gets exactly the brand fallback the finding says it cannot get. (The gradient *is* reachable at `guest.blade.php:247` — one line, a different expression, a different file.)
16. `resources/views/layouts/includes/alerts.blade.php:32` — the partial is orphaned (no `@include` anywhere in `resources/` or `packages/`), `.delete-action` appears in exactly one file (this one), jquery-confirm is not loaded, and **`tests/Feature/Merchant/ValidationFeedbackVisibilityTest.php:599-604` asserts it stays orphaned** because it interpolates messages unescaped into a single-quoted JS literal (P1-SEC-22(b)). Acting on this row would re-wire a known XSS sink to fix its button states.

**staff (1)**

17. `resources/views/users/index.blade.php:99` — line 99 is a comment opener; the glyph at :104 is already `<i class="ti ti-dots-vertical" aria-hidden="true">`, i.e. byte-for-byte the prescribed fix plus an `aria-hidden` the Users-grid twin lacks. `feather` occurs in the file only at 69–71, inside a comment recording what the icon used to be. The defect was real and P2.5-WAVE-4b fixed it; the snapshot predates the commit.

**customers (2)**

18. `resources/views/deliveryboy/index.blade.php:45` — already `<i class="ti ti-dots-vertical" aria-hidden="true">`; zero `feather` across all 25 files of the area, so there is no family to be incoherent with. Acting on it risks reintroducing Feather.
19. `resources/views/store/plan.blade.php:35` — light-mode defect asserted as universal on a false premise. `public/css/custom.css:5291` is a first-party `.text-primary` override **not** scoped to `.dash-header`, reaching this `<i>` at (0,3,3) + `!important`, so in dark mode the dot resolves to the brand lifted toward white while the badge keeps the unmodified fill; `custom.css:5339` adds a third surface-dependent arm. Re-scoped into WAVE-6 rather than dropped.

**commerce-cfg (7)**

20. `resources/views/country/index.blade.php:181` — markup true, surfaces false: `CountryController.php:20` gates on `type == 'super admin'` and the view's own initialiser repeats the test at 337. Operator UI, Phase 06.
21. `resources/views/country/tab.blade.php:33` — nothing renders it. `route('country.tab')` has no caller outside `routes/web.php:467` and the compiled route cache; every repo hit for "country-tab" is the Bootstrap pill id `pills-country-tab`. The view also throws on `$data['country_tab']` (34) because the controller passes `dataTable` (`CountryController.php:158`).
22. `resources/views/country/filter.blade.php:1` — `route('get.country')` has no caller; the State-tab filter is a full-page GET to `route('countries.index')` (`country/index.blade.php:212`), and the `#stateDataTable` container this partial targets exists only in the unreachable `tab.blade.php:83`.
23. `resources/views/woocommerce/product.blade.php:32` — dead CSS. The selector is `.ecom-data-table div.dataTables_wrapper div.dataTables_length`, and `ecom-data-table` never appears as a class on any element in any of the four WooCommerce views — each file contains the string only inside its own `<style>` block. The real wrapper is `.table-responsive` (61/62/63/68); no JS adds the class. The paired `padding-left: 0 !important` at :42 is inert for the same reason.
24. `resources/views/shopify/customer.blade.php:32` — `text-right` is undefined in all seven loaded sheets (the only `.text-right` on disk is `public/assets/css/app.css:2013`, which no view loads) **and** the matching cell is `<td class="Action ignore">` at :49, also unstyled. Header and cells are both start-aligned: they agree, so the claimed visible disagreement does not exist. A dead class name, not an RTL defect.
25. `resources/views/country/tab.blade.php:61` — two of three, not three of four; the two sibling divs are empty (56–60, 62–66) so the row has one visible control and a missing gap is imperceptible; and the file is unreachable (see 21).
26. `resources/views/country/filter.blade.php:38` — the commented-out empty state is on a partial nothing renders, and could not produce the described state anyway: it is a `<td colspan="2">` placed directly under `<tbody>` with no enclosing `<tr>`, against a three-column header (4–6).

### Six sub-claims struck inside findings that survive

- `resources/views/reports/sale_by_product.blade.php:144` — "each body is `$('#loader').fadeOut();` and nothing else" is false for one of the six handlers (this one also has `console.error`). F3 and F10 are **one handler and one edit**, two work-list rows.
- `resources/views/reports/stock_report.blade.php:169` — the named rule is the one that *loses* the cascade; the winner is `public/assets/css/style.css:20169-20175` at (0,2,1). This changes the edit: a `.state-set` fix at (0,1,0) would silently not apply. And it is both themes, not dark only.
- `resources/views/reports/stock_report.blade.php:65` — `.state-set` is not undefined; the file styles it at 65–67 and 110–112 inside a `max-width: 575px` query. It contributes nothing to *font-size*, which is the finding's point.
- `resources/views/reports/order_country_Report.blade.php:135` — "the directive forbids emoji outright" cites a rule the repository does not contain: `PHASE-02-MASTER-EXECUTION-PROMPT.md` has no match for emoji, Tabler or icon family, and the four `docs/` hits all name the `emojionearea` library or use an emoji as an example tag name. The finding survives as internal inconsistency only.
- `resources/views/reports/stock_report.blade.php:261` — the `table-not-wrapped` detector label (see §2).
- `resources/views/users/user_info.blade.php:39` — "`ti-building-store` is the glyph the rest of the product uses for a store": `grep -rho "ti ti-building[a-z-]*" resources/views/` returns zero matches of any kind. The core finding (one glyph for six metrics) is verified; the replacement is a new decision.

---

## 6. What this audit could not see

**It was static only. No screen was rendered, in either language, in either theme, at any viewport.** No browser, no Playwright, no screenshots, no tests run, no file modified. Every measurement is a read of source plus a cascade computed by hand. Two of the 26 refutations — `theme_customize/customize.blade.php:27` and `store/plan.blade.php:35` — turned entirely on which rule wins at computed-value time, which is precisely the question a render answers and a read does not.

### Settled statically — no live pass needed

- **`table-not-wrapped`.** A class-presence question, and I re-verified the whole §2 list today: 20 lines verbatim, `ss-dt-card-body` present in exactly two views in the tree, `components/datatable.blade.php:37` the single emitter. The exclusions are reachability and gating facts (`CountryController.php:20`, zero references to `sku_combinations_edit`), also static.
- **`icon-coherence`, family membership.** Which families load was read from `layouts/app.blade.php:150-153` and `partision/head.blade.php:40-43`, and each proposed replacement glyph was checked against `public/assets/fonts/tabler-icons.min.css`. Two exceptions need eyes: `faq/edit.blade.php:36/58`, where the claim is that **nothing paints** (Line Awesome is defined in no stylesheet) and a render would make it undeniable; and `order_country_Report.blade.php:135`, whose emoji flags are platform-dependent — Windows has no regional-indicator glyphs, so the Windows failure mode (two-letter boxes) cannot be observed from Linux at all.

### Needs a live pass to confirm

- **`offbrand-colour` and every contrast ratio.** All of them — 1.2806:1 at `layouts/global-pagination.blade.php:53`, ≈1.31:1 at `partision/header.blade.php:187`, 1.09:1 recorded for `#E8F8FF` — were computed from a source hex against a hex read from a stylesheet, not sampled from a rendered pixel, and the cascade order was read rather than observed. Needs a dark-mode render: `public/css/custom.css:2212` (`.upgrade-plan-model-card`), `custom.css:1973-1997` (seven `!important` timeline hues), `order/view.blade.php:247/302`, `order/refund_details.blade.php:166`, `theme_customize/customize.blade.php:33/41`, `public/css/custom-color.css:26`.
- **`rtl-physical`, all of it.** Needs `dir="rtl"` at the right breakpoints. `public/assets/css/menu.css:123`'s `right: 20px` resolves against `.dd-item { position: relative }`, which is a render fact. `reports/stock_report.blade.php:31-36` sits inside a `max-width: 767px` query, so it is invisible on a desktop render. `order/view.blade.php:206` depends on `store-syria-ds.css:980` actually moving the chevron. And `layouts/app.blade.php:357` is the one case a single render cannot settle at all: the float is chosen from `app()->getLocale()` (354) while `dir` comes from `$setting['SITE_RTL']` (85), and those are independent — language is `users.language` / the `LANGUAGE` cookie (`header.blade.php:3-9`), SITE_RTL is a store setting. **Four combinations must be driven, and two of them are the defect.**
- **`type-scale`, the fluid sizes.** `.h3` is `calc(1.275rem + 0.3vw)` with a ≥1200px override to 1.5rem (`style.css:239-250`), and `.fs-3`'s ≈24.7px at 1440 was computed, not measured. `auth/login.blade.php:26`'s shrink to ≈21.6px at phone width, and whether `customize.blade.php:50` really stacks two 24px titles, both need a render at ≥1200 and at phone width.
- **`missing-states`, almost entirely.** These are the states that exist only at runtime. Every `#loader` row rests on reading that nothing calls `fadeIn` — sound as a static fact, but whether a merchant perceives the gap depends on latency, and the severity of "no loading treatment" is a latency judgement. The error paths need a **forced-failure** pass that a static read cannot produce: `components/ss/bar-chart.blade.php:172-177`, `product/edit.blade.php:1096`, `product/create.blade.php:873`, `shippingzone/create.blade.php:45`, `users/user_info.blade.php:196`, and the six report handlers. `order/refund_details.blade.php:203`'s flash — four buttons visible then hidden in `$(document).ready()` — is a timing artefact that only a render shows.
- **`uppercase-arabic`.** The mechanism (Arabic is unicameral) is not in doubt; which rule wins is. The refuted `store-syria-ds.css:2262` finding is the proof: the audit read a comment block as live CSS and got both the rule and the remedy backwards. Every surviving row here needs an Arabic render to confirm the transform still applies — in particular `public/assets/css/style.css:27498` through the four unwrapped tables, and whether `components/primary-button.blade.php:1`'s `.uppercase` really beats everything loaded after it.

### Why a shared dev server made parallel live measurement unsafe

Ten areas were audited in parallel against one checkout. A live pass cannot be parallelised the same way, for four reasons that are specific to this codebase, not generic caution:

1. **Tenant context is global to the session, and silent when absent.** `config/tenancy.php` sets `null_tenant => 'open'`, so when no tenant resolves the scope adds no predicate — an agent switching store context changes what another agent's screen renders with no visible cue and no error.
2. **Theme and locale are stored settings, not per-request.** `dir` comes from `$setting['SITE_RTL']` (`layouts/app.blade.php:85`) and the body colour class from the settings read at `app.blade.php:42-57`. One agent flipping to Arabic or to dark mode re-renders every other agent's screenshots — and the dark/light arm is exactly what half the colour findings turn on. The audit's own refutation of `app.blade.php:374` shows how easily the wrong arm gets attributed.
3. **Table state persists per browser.** `buildDataTable()` ships `stateSave` with `ss-colvis` and `ss-density`, so one agent's column or density choice changes another agent's table screenshot — on the very tables §2 is about.
4. **most models are `Cachable`, and several handlers read the platform admin through `Cache::remember('admin_details', 3600, …)`.** A fixture one agent writes is served stale to another; this repository has three measured false readings from exactly that mechanism, and under `CACHE_STORE=array` the stale row survives for the rest of the run.

A live pass therefore has to be **serialised one area at a time with locale, theme and tenant pinned per run, and `Cache::forget('admin_details')` between fixture and request** — or given one dev server and one browser profile per agent. The cheapest sequencing is to run it per wave, immediately after that wave's edits, rather than as one global verification pass.

### One more thing it could not see: its own staleness

The snapshot drifted from the tree in two measured ways — `resources/views/users/index.blade.php` is +5 lines for everything at or after 99, and the `app/Helper/helper.php` citations disagree by 5–6 lines across three areas. Two refutations (§5 items 17 and 18) are purely that drift: both report a Feather kebab a shipped wave already replaced. **A static audit cannot tell "not yet fixed" from "fixed since I read it."** Re-anchor every line number against the tree before any edit, and re-run the three per-area censuses that a shipped wave can invalidate: the Feather inventory, the `ss-dt-card-body` inventory, and the `@forelse`/`<x-ss.empty>` adoption list.
---

## Found during P2.5-CLOSURE and NOT fixed: 12 controller view literals that do not resolve [2026-11-10]

Chasing one of them — `ProductController::sku_combination()` returning
`view('product.sku_combinations')`, a view that exists nowhere in the repository — made it worth
asking how many more there are. Every `view('…')` string literal in `app/Http/Controllers` was
reflected and checked against the real view finder:

```
distinct view literals checked: 268
MISSING: 12
  Auth/AuthenticatedSessionController.php  ->  auth.customer_login
  CartController.php                       ->  front_end.pages.checkout-amount
  CartController.php                       ->  front_end.pages.checkout-product-list
  CurrencyRateController.php               ->  currency_rates.index
  HomeController.php                       ->  main_file
  OtpIntegrationController.php             ->  otp.integration
  ProductAttributeOptionController.php     ->  attribute.index
  ProductController.php                    ->  product.sku_combinations
  SupportTicketController.php              ->  403
  TestimonialController.php                ->  other_page.contact_us
  TestimonialController.php                ->  other_page.privacy
  TestimonialController.php                ->  other_page.terms
```

A literal that does not resolve is an uncaught `InvalidArgumentException` — HTTP 500 — for anyone
who reaches that branch.

**What is settled and what is not.** `product.sku_combinations` is settled: `find . -name
"sku_combination*"` finds only `sku_combinations_edit.blade.php`, so it is absent from the whole
tree, and its route is classified OUT OF SCOPE in the coverage matrix with that measurement.

**The other eleven are NOT settled, and must not be reported as eleven defects.** The measurement
was taken with **0 add-ons active**, and `CLAUDE.md` records that no WorkDo module loads unless an
`add_on_managers` row says so — several of these names sit in namespaces a module could register
(`otp.`, `currency_rates.`, `other_page.`, `front_end.pages.`). Each needs two further checks before
it is called a defect:

1. does an active module provide the view? (re-run the census with the relevant add-ons enabled)
2. is the branch reachable at all? (`SupportTicketController -> '403'` looks like a guard arm; a
   dead branch is a different and much smaller finding than a live one)

**Why it is not fixed here.** Eleven handlers across nine controllers, most of them storefront or
module surfaces, is a work package of its own and none of it is Phase 2.5 Merchant Experience. The
census is cheap to re-run and is written out above so the next person starts from a measurement
rather than a hunch.

## 6. Addendum — `menu/edit.blade.php` re-measured, 2026-12-06 (`P2.5-F-02`)

Taken before redesigning the surface, because the first "defect" found on it was a defect that is
not there. Every statement here is asserted in both directions by
`tests/Unit/Ui/MenuEditorDeadMarkupCensusTest`, and seven inversions of it were run and caught
(`tests/Support/bin/mutate-p25-f02-menu-editor.py`). **No status in this document is promoted and no
visual or linguistic acceptance is claimed** — nothing below was seen in a browser.

**Two of this document's own citations were corrected in place above**, both because they point into
code that never renders.

**A. The whole of `272–375` and the `@if` side of `378–399` are unreachable.** The view's only
renderer is `MenuController::edit(Menu $menu)` — one `view('menu.edit')` call in the tree, route-model
bound — so `$menu` is always a model, and `Model::__toString()` makes `@if ($menu == '')` the string
comparison `'[]' == ''` for an empty model, `'{…}' == ''` for a loaded one. Never true. This is why
the `<h5>` at 379 and three of the seven `pull-right` buttons are not repairs.

**B. A dark-mode finding that does not exist, withdrawn.** The view's `@push('css')` block hard-codes
`background: #ffffff`, `background: #f8f9fa` and `color: #333` — three light-mode literals on a
dual-scheme admin. All three rules are scoped to `#menuitems`, and **no view under
`resources/views/menu/` renders `id="menuitems"`** (measured across all five). The selector's only
other appearances are the three CSS comments above the rules saying *"only inside #menuitems"* — the
census-reads-comments trap supplying most of the evidence for its own finding. Tokenising those
literals would have left a contrast harness reading identically before and after.

**C. `custom-control` / `custom-checkbox` / `custom-control-label` are NOT one removable group.** In
the 25 stylesheets the admin layout loads, `custom-control` and `custom-checkbox` match **nothing**
while `custom-control-label` matches **six**. A sweep keyed on "the Bootstrap 4 custom-form classes"
would unstyle every checkbox label on the screen. (`custom-checkbox` *is* declared once more, inline
in the view's own dead `#menuitems` block — so the honest claim is "no declaration that can ever
apply", not "no declaration". The same correction was needed for `pull-right` on the support-ticket
slice, where the one declaration is summernote's, scoped to `.note-status-output`.)

**D. A live defect this document does not list: `id="accordionExample "` has a trailing space.** **Six**
`data-bs-parent="#accordionExample"` attributes reference it, **four** of them on the live path. (This
paragraph said *five* when first written, from a `grep -n` list read off the screen that dropped the
last one; the census assertion was written against five, went red immediately, and that is how the
sixth was found. The split is now asserted parser-free by counting above the first dead condition,
so a sixth arriving on the live path cannot hide inside an unchanged total.) An `id`
is matched literally, so `querySelector('#accordionExample')` — which is what Bootstrap resolves —
finds nothing: the accordion's exclusive-open behaviour is declared four times on the live path and
wired zero. A merchant can leave every panel open at once. One character.

**E. `validation-required` is styled by nothing.** All four of this view's required markers use it,
no loaded sheet declares it, and the design system's `.ss-label__required` does exist — so it is a
wrong-class defect rather than a missing feature. All four sit in the dead branches, so the live path
has **no** required markers at all; `RequiredFieldMarkerTest` cannot see them because it pairs a
required control with its label, and these have none. That is the same blind spot the POS till slice
surfaced on `pos/index.blade.php`.

**F. Duplicate and empty ids, live counts:** `id="COD"` four times (**three live**), six `id=""`, and
five pairs (`select-all-brands`, `custom-links`, `brands-list`, `add-pages`, `add-brands`) each with
exactly **one** live copy — which is what makes the pairs harmless today, so a claim that labels bind
to the wrong control here would be false. `data-toggle=` appears once (Bootstrap 4, inert) against
six `data-bs-toggle=`.

**G. ESTABLISHED, same day: the live path leaves exactly THREE `<div>`s unclosed.** The source
counts balance at 65/65 only because the dead branches contribute closers that are never sent, which
is why a static count cannot answer it. Three hand-written Blade-branch parses disagreed — the first
said 3, the two after it said 0 — so the previous paragraph of this addendum recorded **no claim**.
The render says **3**, measured on all four legs (en/ar × light/dark) against a control page through
the same admin layout that balances at 0: `tests/Feature/Merchant/MenuEditorLivePathRendersTest`.

So the first parser was right and the two that followed were wrong, and **nobody could have known
which to believe without the render** — which is the argument for the instrument, not an argument
that hand parses are always wrong. Two details that change the published figure:

* **Scripts must be stripped.** The raw page reads **+4**; one `<div` is inside a JavaScript
  template literal that assembles menu rows at runtime. Counting tags in script text counts source,
  not DOM, and would have published the figure one too high.
* **The repair is not "add three closers".** The browser auto-closes them at `</body>`, so content
  after them nests inside the builder's columns instead of beside them. Three closers in the wrong
  place balance the count and move the layout. This lane took no capture and measured no pixel, so
  it cannot tell the difference: the test **pins 3** rather than asserting 0, so the repair shows up
  as a red case for whoever makes it with a screen in front of them, and a fourth unclosed div shows
  up too. Pinning is not blessing.

**G (CLOSED 2026-12-06) — THE THREE ARE FOUND AND REPAIRED, AND THE PARAGRAPH ABOVE SET THE
CONDITION THAT WAS MET RATHER THAN WAIVED.** It said the repair needs a capture because *"three
closers in the wrong place balance the count and move the layout"*, and the test pinned **3** so the
repair would arrive as a red case *"for whoever makes it with a screen in front of them"*. That is
how it went: `docs/development/phase-2.5/tools/measure-menu-editor-grid.cjs` drove the real route in
four combinations and at four viewport widths, before and after, and the two pinned cases are now
asserted at **0**. Evidence, with eight `P2.5-B-02` sidecars and a PASS from
`verify-capture-assertions.php`: `evidence/f02-menu-editor-grid-2026-12-06/`.

**Where they were, and why every earlier guess looked outside the view.** An orphaned right-hand
column — `<div class="col-xxl-9 col-lg-7 col-md-6 cat-view">` opened OUTSIDE the `@if ($menu == '')`
branch that holds its content and its closer — plus the section's two outermost closers, for
`col-xl-12` and its own `row`. Closers pair LIFO, so the rendered page's stack dump named
`dash-container` and `dash-content`: **two elements this view does not contain**. That is what made
the defect look like shared chrome and therefore `D-25`'s. Four other admin screens measured
**balanced on the same shell** (`/dashboard`, `/product`, `/order`, `/profile`), which refuted it.

**What it cost, which is the part no instrument in this document could have reported.** The browser
recovers by making the real content column a CHILD of the orphan, and then sizes it to a fraction of
the width the grid had already given it: **598px inside 821px at 1440, and 236px inside 339px at
768** — an item editor barely wider than a phone, on a screen two columns wide. After the repair the
outer column's painted box is **identical at every width** (same w, h, x and y; `scrollWidth` never
over the viewport) and the content fills it: **+37% at 1440, +40% at 1200, +39% at 1024, +44% at
768**. So this was never a tidy-up. It was a quarter of the editor, and it was invisible to a source
census (source balances 65/65), to a status assertion (HTTP 200), and to looking at the screen.

**And `col-sm-9` was never the picker column's complement.** That column is `col-xxl-3 col-lg-5
col-md-6`, so 6+9 and 5+9 both overflow a 12-column row; the content column now carries the widths
the dead branch's own newer markup declares. Pinned by three new mutants — re-orphan the column,
remove the two closers, revert to `col-sm-9` — all caught, roster **15 as declared**. The third is
exactly the "balanced and still wrong" case this paragraph warned about, which is why balance alone
is not what the test asserts.

**H. A live defect neither this document nor the census could see: `Create Menu` gates the whole
left column.** `MenuController::edit()` admits anyone with `Edit Menu`, and all four live "Add to
Menu" buttons are inside `@permission('Create Menu')`. An edit-only merchant is therefore served the
three pickers, every checkbox and every "Select All" label — and **nothing that submits**. Asserted
in both directions (4 buttons with the permission, 0 without). Found by accident: the `pull-right`
count case expected 4 and got **0**, because the fixture held only `Edit Menu`. A fixture granted
everything would never have shown the gate; a fixture granted too little would have reported "the
buttons are missing" as a rendering defect. So the `pull-right` repair row is **four buttons, for a
merchant who holds `Create Menu`**.

**REPAIRED the same day, on the owner-side decision that a dead form is broken rather than
conservative.** The picker column now shares the buttons' single `@permission('Create Menu')`, with
an `@else` carrying a design-system read-only state (`<x-ss.empty>`, `lock` icon, two new keys in
both catalogues; **no linguistic acceptance claimed**). A merchant with `Edit Menu` alone keeps the
half of the screen that permission is for — renaming the menu and reordering its items — and is told
why the other half is absent, instead of being handed three pickers, every checkbox, every "Select
All" and nothing that submits.

Four things about the repair worth carrying:

* **One predicate, not two.** `@permission` compiles to a plain `if`, so the `@else` shares the exact
  condition that gates the buttons. A fresh `isAbleTo()` or a view variable would be a second
  spelling of the same check, which is how a gated control outlives its gate. The census pins the
  directive opening the column directly, so re-expressing it as an `@if` fails.
* **The four inner button gates were KEPT, not tidied away**, and the roster records that as a
  deliberately-equivalent mutation: removing one survives, because the button now also sits inside
  the column gate. They stay so that a later change narrowing the outer wrapper does not expose four
  submit controls at once.
* **The eight surviving controls are asserted by name, not as a group** — three "Select All"s, three
  checkbox classes and the two custom-link fields. The defect was precisely that *some* of the
  column was gated and the rest was not, so a group assertion keyed on the gated half would have
  read clean throughout.
* **Both permission branches render +3 unclosed divs** (edit-only 63/60, create+edit 89/86), which
  does two things: it proves the `@else` this slice wrote is itself balanced — a leak there would be
  invisible, since the pinned figure belongs to the other branch — and it **locates** the three.
  They survive a branch rendering none of the four picker accordions, so they are not in the
  pickers. Start in the right-hand column and the shared shell.

The accordion id (item D) stays unrepaired by decision: wiring exclusive-open is a behaviour change
on a screen where a merchant may legitimately want two pickers open, so it is pinned in both
directions rather than changed.

**I. The `:409` empty-state row is confirmed by the render, and its instrument has a trap.** With no
menu items, neither `#nestable` nor `ol.dd-list` reaches the page, while the instruction line above
them does — functional-looking and with no drop target, on the first render of every new menu. **But
an assertion that `id="nestable"` is absent from the response PASSES FOR THE WRONG REASON unless
`<script>` blocks are stripped first:** `menu/script.blade.php`'s `#nestable`-absent path builds the
container from a template literal containing `<div class="dd" id="nestable"><ol class="dd-list">`, so
the needle finds the script that would create the element and concludes the element is there. That is
the census-reads-prose trap in a third syntax — after a PHP docblock and a Blade comment — and the
first one that *inverts* a finding rather than merely satisfying one.

**J. The instruments, and the two mutations that found holes in them.** Ten inversions,
`tests/Support/bin/mutate-p25-f02-menu-editor.py`, **10 of 10 caught**, with `--check` ratcheted in
the Unit suite by `tests/Unit/Ui/MenuEditorMutationRosterIsLiveTest` so a dead anchor cannot read as
a survivor. Two entries survived their first run, and both were worth more than the eight that
passed:

* **Renaming the design system's base `.ss-label__required` rule left the census GREEN.** The sheet
  also carries `[data-ss-theme="dark"] .modal-content .ss-label__required`, so a search for the
  class anywhere in the file is satisfied by a rule that paints only inside a modal in dark mode.
  *"Declared somewhere"* is not *"declared in a way that applies"* — the third time that distinction
  has mattered on this branch, after `pull-right` and `custom-control-label`. The census now pins an
  **unqualified** rule.
* **The other survivor was an equivalent mutation, not a weak test.** Changing the dead condition to
  `$menu->name == ''` is *also* false for a named menu, so the branch stayed dead and the mutation
  changed nothing observable. An equivalent mutation reads exactly like a weak assertion in the
  report, and the only way to tell them apart is to work out what the mutant actually does. The
  entry now uses `!=`.

A third hole was in the tooling rather than in a test: the first draft of the battery reimplemented
`mutate.py`'s apply/restore loop and **silently dropped the view's executable bit**, visible only as
a `mode change 100755 => 100644` with an empty diff. It now calls the shared harness, which is also
where `--check` and the exactly-one-occurrence rule come from.
