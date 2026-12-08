# Store Syria — Web Design System

Phase 01 / Sprint 01 foundation, rebranded onto the real logo in Phase 2.5. One global stylesheet,
additive only.

- **Stylesheet:** `public/css/store-syria-ds.css`
- **Gallery:** `docs/design-system/gallery.html` — open it from a checkout; it loads the real
  stylesheet by relative path, and the two buttons at the top flip `dir` and `data-ss-theme`.
- **Forward architecture:** [`ADMIN-LAYOUT-ARCHITECTURE.md`](ADMIN-LAYOUT-ARCHITECTURE.md)

---

## How a page gets the system — it already has it

**The stylesheet is GLOBAL.** `resources/views/layouts/app.blade.php:225` links it for every page
that uses the admin layout, and `public/js/store-syria-ds.js` follows it at `:231`. Using the
system is therefore just putting `.ss-*` classes on markup; there is nothing to include.

Then wrap the page content in `.ss-scope`, which sets the font, colour and box-sizing context.

```blade
{{-- Only for a screen OUTSIDE the admin layout (guest, theme_layout). --}}
@push('css')
    @include('layouts.includes.store-syria-ds')
@endpush
```

The per-screen include still exists and still works, but inside the admin layout it is a **no-op
duplicate link** — it is kept only so a screen that does not use that layout can still opt in.

> **Corrected 2026-11-03 (Phase 2.5).** This section used to describe opt-in as *the* mechanism,
> under a heading "Why opt-in rather than global" arguing that a foundation sprint must not be
> able to regress a screen it never touched. **That argument was accepted and then overtaken by
> P2-04-5**, which promoted both the stylesheet and the behaviour into the layout: the order
> list's quick-preview panel rendered with an empty body and never fetched, across eight measured
> screenshot combinations, precisely because that screen had not opted in. The reasoning is kept
> here because it is the reason the original design was right at the time; the mechanism it
> describes is no longer what the code does.
>
> One practical consequence for anyone auditing: **grepping views for `store-syria-ds` no longer
> tells you which screens use the design system.** It returns the handful of files that still
> carry the include, and reads as "almost nothing adopted it", which is wrong. Grep for `ss-`
> classes instead.

### Where it sits in the cascade, measured

`@stack('css')` is at `app.blade.php:328`; the design system is linked earlier, at `:225`.

> **Corrected 2026-11-03 (Phase 2.5).** This section used to claim `@stack('css')` was
> "the **last** stylesheet position in `<head>` — after every vendor sheet" and concluded
> "**Nothing needs `!important` to win the cascade.**" **Measured in the running admin
> (`/category`, merchant session): the page loads 25 stylesheets and this one is 15th.** Ten load
> after it — `flatpickr`, `summernote-bs4`, `emojionearea`, `calendar.css`, two DataTables sheets,
> a blocked cross-origin Leaflet sheet, and **three inline `<style>` blocks**.
>
> So the conclusion does not hold in general. It holds where it matters most — every `--ss-*`
> property and every `.ss-*` class is unique to this system, so none of those later sheets names
> them — but an `!important` host declaration on a *shared* selector still wins, and that is a
> real mechanism rather than a hypothetical: it is what the P2.5-A-01/A-02 rules in `custom.css`
> exist to beat, and what drives the order grid and refund findings in the Phase 2.5 audit.
> **Do not assume a `.ss-*` rule wins over the host on an element that also carries a host class.**

### Why it cannot collide with the host

Every custom property is `--ss-*` and every class is `.ss-*`. **This stylesheet never styles a
bare element selector.** Adding the `<link>` to a page therefore cannot restyle existing markup —
only elements that explicitly carry an `ss-` class are affected. That is also what keeps it from
overriding a merchant's hand-written Custom CSS, even though it loads after it.

---

## Token layers

Three layers. Components only ever read layer 2.

| Layer | Example | Rule |
|---|---|---|
| 1 — primitives | `--ss-teal-800`, `--ss-grey-200` | Raw ramps. Components must not reference these. |
| 2 — semantic | `--ss-brand`, `--ss-fg-muted`, `--ss-border-strong` | The contract. Renaming one is a breaking change. |
| 3 — components | `.ss-btn`, `.ss-card`, `.ss-table` | Consume layer 2 only. |

### Colour

The brand ramp is built on the **Store Syria logo**, a blue-to-cyan gradient. The authoritative
artwork is committed at `docs/design-system/brand/store-syria-logo-reference.png`, and the numbers
below are measured from its 30,235 chromatic pixels rather than chosen:

| | |
|---|---|
| hue span | **189.4° – 218.9°**, in two dense bands around 191° and 217° |
| `#335DA8` | hue 218.5° — the single most common chromatic colour, 3,644 pixels |
| `#0EAED1` | hue 190.8° — the centre of the cyan band; 27% of pixels within 3° |

Both reproduce the owner's own sampled values. `App\Support\Branding\StoreSyriaBrand` is the one
place those two constants live, and the admin layout, this stylesheet and the Flutter admin all
cite it. `tests/Unit/Ui/StoreSyriaBrandTokensTest.php` **opens that PNG at run time** and fails if a
brand token leaves the gradient — the check that did not exist the first time round.

**Blue is primary and cyan is the accent** because only the blue can carry a white label: at hue
218° a step light enough to still feel like the brand clears 4.5:1 on white (`#335da8` measures
6.42:1), while the cyan does not reach 4.5:1 until it has darkened to a petrol. Cyan therefore does
the work its surface suits — accents, the dark-mode brand, the gradient.

Steps pinned by contrast rather than by taste:

| Token | Value | Why |
|---|---|---|
| `--ss-brand` | `#335da8` (blue 600) | The logo's own blue. **6.42:1** on white, for button labels. |
| `--ss-focus-ring` | `#4f77c0` (blue 500) | **4.44:1** — clears the 3:1 non-text threshold (WCAG 1.4.11). |
| `--ss-brand-accent` | `#138ba5` (cyan 700) | **3.99:1**. cyan-600 measures 2.60:1 and fails, exactly as teal-600 did. |
| dark `--ss-brand` | `#2ac3e5` (cyan 500) | **7.40:1** on the host's dark page. Derived, not the light hex re-used. |
| `--ss-grey-400` | `#888c93` | Input borders — 3.38:1 on white. |
| `--ss-grey-500` | `#6b6f76` | Meta text — 5.05:1 on white. |

**The neutrals are blue-biased, and were re-biased with the brand.** Every grey sat at hue 168–180°
to sit with the old teal; a grey tuned to a teal brand reads green beside a blue one. They moved to
218° at unchanged HSL lightness and saturation, which also brought them into the same family as the
host's own dark page (`#22242c`, hue 228°) that the dark cards float on.

**Informational moved off blue.** It sat at hue 208.5°, ten degrees from the new brand — two
saturated blues nobody could tell apart. It is now indigo (`#3f3a8f`), 40° clear of the brand and
70°+ clear of every other status, which is what the owner's "keep status colours semantically
distinct" requires once the brand lands on blue.

> **Corrected 2026-11-03 (Phase 2.5).** This section used to say the ramp came from "the merchant's
> **own logo mark** (`uploads/2/*logoStore.svg`, a 168-197° teal-green gradient with a median hue
> of 177°)" at hue 172°. The derivation was sound and the source was wrong: that path is an upload
> under **store id 2** — a tenant's own file, whose embedded artwork is a teal-green *recolour* of
> this same mark (measured 167.2–197.5°, median 177.3°). The owner's correction of 2026-11-03 names
> the blue-cyan original as the identity. The retired teal primitives are kept in the stylesheet,
> consumed by nothing, so a per-store override or a merchant's Custom CSS naming one still resolves.
>
> The claim that `--ss-brand` and `--ss-focus-ring` were the *lightest* steps clearing their
> thresholds was true on the teal hue and is **not** true on blue — they clear them with margin
> instead. The ramp's spacing is what the rest of the system is built on, so the steps were kept and
> the claim restated rather than the colours re-solved.

**The host chrome follows the same brand.** A store that has chosen no colour of its own used to get
`theme-3` (`#10B77F`, hue 160° — 29.5° outside the gradient), so design-system components painted
blue while the sidebar and every `.btn-primary` beside them stayed green: two identities on one
page, measured in the running admin. The layout's fallback is now `custom-color` plus
`StoreSyriaBrand::CHROME_DEFAULT`, which is the host's **own** mechanism — `public/css/custom-color.css`
drives 39 selectors off `--color-customColor`, the active sidebar item among them — so nothing in
`packages/workdo/` or `assets/css/` is edited. A store that *has* chosen a colour still wins;
white-labelling is unchanged.

`docs/development/phase-2.5/tools/find-offbrand-colours.cjs` walks a rendered screen and reports
every computed colour outside the gradient that is not a semantic status, which is how "the brand is
applied" is checked here rather than by looking at a screenshot.

**Every foreground/background pair is machine-verified.** **58** pairs across light and dark are
checked against WCAG 2.1 AA; see "Verification" below.

> *Corrected 2026-11-03.* This said **40**, and the quoted output below said `ALL 40 PAIRS PASS`
> over `identical (35 tokens)`. The checker has reported **58 pairs** and **37 tokens** since the
> suite grew past Sprint 01, so both numbers had been stale for some time — a transcript pasted
> once and never re-run. Found by an adversarial reviewer that cited the README as corroboration
> for a finding and then discovered the README was the thing out of date. A quoted figure with no
> date is a claim about a command nobody has executed lately.

### Typography

`--ss-font-sans` inherits the host's own family via `var(--bs-body-font-family, "Open Sans")`, so
no second webfont is downloaded. Arabic families (`Noto Sans Arabic`, `Cairo`, `Tajawal`) follow
immediately, **before** any Latin fallback, so an Arabic glyph is never served out of a Latin
font's substitution table.

Inputs are `16px` (`--ss-text-md`) and must stay there: anything smaller makes iOS Safari zoom the
viewport on focus. Body text is `14px`, matching admin density.

---

## RTL

**There is no `-rtl` counterpart to this file and there must never be one.**

The host's approach is a full mirrored copy: `public/css/rtl-custom.css` is a 4,265-line duplicate
of `custom.css`, swapped server-side. Every change has to be made twice or the two directions
drift. This system instead uses **CSS logical properties** throughout — `margin-inline-*`,
`padding-inline-*`, `border-inline-*`, `inset-inline-*`, `text-align: start/end` — so the same
bytes lay out correctly in both directions.

Two host behaviours constrain anything written here:

1. **It depends which layout the page uses, and the two disagree.**

   | layout | serves | LTR emits |
   |---|---|---|
   | `layouts/app.blade.php:68` | the **merchant admin** | `dir="ltr"` |
   | `layouts/main.blade.php:6` | the **storefront / guest** pages | `dir=""` |

   So inside the admin — which is what this design system is for — **`[dir="ltr"]` does match**,
   and `:not([dir="rtl"])` is not needed to reach LTR. On a guest or theme page that opts the
   stylesheet in, it does not.

   *Corrected 2026-11-03 (Phase 2.5), twice. This first said LTR emits `dir=""` and that a
   `[dir="ltr"]` selector "will never match", citing line 54. That was measured against the
   running admin and replaced with the `app.blade.php:68` behaviour — and the replacement was
   **also** incomplete: `dir=""` is real, in `main.blade.php:6`, so the original sentence was
   right about the wrong layout. Both lines are quoted above rather than summarised.
   `check-dark-form-surfaces-live.cjs` asserts the admin's value on every run, in both
   directions; nothing asserts the storefront's.*

   The guidance that followed from it is unchanged and still right, for a better reason:
   **write the default rule for LTR and override under `[dir="rtl"]`.** Not because the LTR
   selector cannot match, but because one unqualified rule plus one override is less to keep in
   step than two mirrored rules — and because logical properties make most overrides unnecessary.
2. **Bootstrap's `.ms-*` / `.me-*` / `.text-start` utilities are physical**, and are flipped by
   building a separate stylesheet — not logical. Do not mix them into `.ss-*` markup; use the
   system's own spacing utilities or logical properties.

Arabic and Hebrew force RTL regardless of the `SITE_RTL` setting (`app.blade.php:48-50`).

---

## Dark mode

An opted-in page follows the host's dark layout automatically. The host does not mark dark mode
with a class: its `cust_darklayout` setting swaps the stylesheet in `#main-style-link` to
`style-dark.css` or `rtl-style-dark.css`. The opt-in partial reads that same element in `<head>`,
before the body paints, and sets `data-ss-theme="dark"` on `<html>`. It reads the layout's own
signal, so the two cannot disagree, and no dark card ever flashes light. It also follows the
brand-settings page, which swaps that stylesheet live when the dark-layout switch is toggled, and
it never removes a `data-ss-theme` a page set for itself.

The host's dark stylesheets also force every `<p>` to `#808191` with `!important`. On a dark card
that is 3.42:1, so the system's secondary-text classes restate their colour with `!important`
(see "Host override defence" in the stylesheet); they measure 6.03:1.

Dark surfaces are tuned to the **host's** dark page (`#22242c`), not to `--ss-bg`: a card sits a
touch lighter than that page, or it reads as a hole. Text and borders were re-solved against them.

You can also set `data-ss-theme="dark"` on any container yourself, or `"auto"` to follow
`prefers-color-scheme`. The `auto` scope is a copy of the dark one — CSS cannot share one block
between the two selectors — so the contrast checker fails if the two ever differ.

This matters on the pilot in particular: under the dark layout, the original screen rendered its
option names white on white (1.00:1, measured). The redesign renders them at 11.10:1.

---

## Components

Buttons · form fields (input, select, textarea, label, hint, error) · card · badges and status
dots · table (sortable headers, stacked-on-mobile variant) · toolbar with search and filters ·
empty state · skeleton loading · alerts · tabs · dialog · page header · breadcrumbs · sortable
list · visually-hidden and skip-link utilities.

See the gallery for every variant and state rendered live.

### Which table vehicle — the one decision this system makes twice

**The merchant admin has two table systems, and picking the wrong one leaves a class that is
inert.** Both are part of the design system; neither is a fallback for the other. The question
that decides it is not how the table looks, it is **whether a library initialises it**.

| | the table is initialised by a library | the table is static markup |
|---|---|---|
| vehicle | **`.ss-dt-card-body` on an ancestor** of the table | **`.ss-table ss-table--stack` on the table itself** |
| why | every rule is keyed `` `.ss-dt-card-body table.dataTable` ``, and `dataTable` only exists at run time — simple-datatables adds it via `public/js/custom.js`, jQuery DataTables via `.DataTable()` | `table.dataTable` never matches static markup, so `.ss-dt-card-body` would be a class that does nothing |
| what it brings | 13px semibold sentence-case headers, dark-safe row rule, row hover, tabular figures, pinned action column, themed empty state | `text-align: start` (mirrors with no RTL arm), sticky muted header, dark-safe row rule, `.ss-table__num` for money, `.ss-table__sort` as a real `<button>` |
| phone | `--stack` is implicit: `observeStackedTables()` selects `.ss-dt-card-body table` | `--stack` is explicit and must be asked for |

Three rules come with it, each of which has cost a defect here:

- **The class must be on an ANCESTOR in the parsed tree, not merely present in the file.** A
  wrapper added to the wrong element reads identically to a grep and does nothing on the page.
- **Never `ss-table--stack` without the `ss-table` base.** The stacked CSS keys on
  `.ss-table.ss-table--stack` and goes inert, while `observeStackedTables()` still matches
  `.ss-table--stack` and states ARIA roles on a table that was never set to `display: block`.
- **A scroll wrapper holding a visually hidden element needs `.ss-table-wrap`, not only
  Bootstrap's `.table-responsive`.** `.ss-visually-hidden` is `position: absolute`, so inside a
  static scroll container its containing block sits *outside* the scroller: measured at +484px of
  document overflow at 390px from one hidden label. `.ss-table-wrap` is the positioning context.
  Add it alongside `.table-responsive`; do not replace Bootstrap's class, which the vendored
  modules' escaping dropdowns rely on.

- **A COLUMN table stacks; a LABEL/VALUE table must not.** `labelTableCells()` reads a cell's
  label from `thead tr` — not from `scope`, which it never looks at. So a table with a
  `<thead><tr>` stacks correctly and every card cell carries its column name, while a table whose
  rows are `<th scope="row">` label + value has no column headings to read and stacking it
  produces cards of unlabelled values. Those get `.ss-table` for the typography and deliberately
  **not** `--stack`; they are already two columns wide and fit a phone. And write the `<tr>`
  explicitly: the HTML parser inserts one for a bare `<th>` inside `<thead>`, so the browser is
  fine either way, but a stacked table whose headings depend on parser error recovery is a
  contract no source census — and no reader — can verify from the markup.

Both vehicles are deliberately **scoped**. An unscoped table rule reaches every table in all 70
vendored WorkDo modules, which `DesignSystemStylesheetScopeTest` refuses — so joining a table to
the system is always an opt-in, one table at a time.

**The census is `tests/Unit/Ui/EveryTableIsOnATableVehicleTest`, and this paragraph used to name
the wrong one.** It said `MerchantResidualTablesUseDesignSystemTest` *"enumerates the safe set, so
a merchant table added tomorrow is a finding by default"*, which was not true of it: its
population is **fifteen file names**, so a table on a sixteenth screen was invisible to it. That
was measured, not argued — the operator's Phase 05 and 06 dashboards were carrying **twenty**
tables on neither vehicle, `/platform/analytics` among them, on screens that list was never going
to name. The replacement walks **every Blade file under `resources/views`** and requires each
table to be on a vehicle or its file to be declared in an exemption list with a written reason, so
a new screen with a bare table fails without anybody remembering the test exists. The older test
is kept: it holds the fifteen screens' other properties (numeric alignment, `scope`, the
`ss-dt-num` treatment) that the wider census does not ask about.

### Conventions worth knowing

- **State comes from ARIA, not from classes.** Invalid fields key off `aria-invalid="true"`,
  busy buttons off `aria-busy="true"`, selected tabs off `aria-selected`, sorted columns off
  `aria-sort`. The visual state and the accessible state therefore cannot drift apart.
- **Focus uses `:focus-visible`**, so a pointer user never sees a ring they did not ask for and a
  keyboard user always does. The ring is 2px with a 2px offset.
- **Solid danger is reserved for the confirming action in a dialog.** Row-level deletes use
  `.ss-btn--danger-quiet`, so a long table is not a wall of red.
- **Icon-only buttons carry `.ss-visually-hidden` text naming the record** — "Delete Linen shirt",
  not "Delete".
- `prefers-reduced-motion`, `forced-colors` and `print` are all handled.

---

## Verification

Both of these are executed, not asserted. The scripts are committed under
[`tools/`](tools/README.md) and reproduce these numbers against the committed stylesheet.

**Contrast** — resolves `var()` chains and keeps the light and dark scopes separate, so the ratios
are the ones a browser actually computes; it also fails if the `auto` scope drifts from `dark`:

```
=== AUTO SCOPE vs DARK SCOPE ===
  identical (37 tokens)

ALL 58 PAIRS PASS (light + dark)
```

**Browser** — Chromium 141 (Playwright's browser revision 1194), against the real
Blade-rendered markup and the real `public/` stylesheets: keyboard traversal, focus-ring presence
and contrast, tab order, accessible names read from Chromium's accessibility tree, 28 overflow
checks (7 widths × English and Arabic × with and without records), RTL mirroring, the
preserved-functionality contract, permission gating, the host's dark layout including its forced
paragraph colour and its runtime toggle, and a before/after comparison against the pre-sprint view:

```
66 PASSED, 0 FAILED
```

---

## Adding to the system

1. Add the semantic token first if the component needs a new colour; never let a component reach
   into a layer-1 primitive.
2. Add the new foreground/background pair to the contrast checker and re-run it.
3. Use logical properties only. If you type `left` or `right`, stop.
4. Render it in the gallery in all four combinations (LTR/RTL × light/dark) before committing.

---

## `.ss-iconbadge` — a decorative tinted tile for a section glyph (`P2.5-C-01`, 2026-12-06)

```html
<div class="ss-iconbadge ss-iconbadge--info" aria-hidden="true">
    <svg viewBox="0 0 36 36" fill="none">…</svg>
</div>
<h5 class="mb-0">{{ __('Shipping Information') }}</h5>
```

A 2.75rem square, `border-radius: var(--ss-radius-sm)`, holding a 2.25rem inline `<svg>`. Two
variants, `--info` and `--danger`, which take their tint from `--ss-*-bg` and their ink from
`--ss-*-fg`; both pairs have values in `:root`, `[data-ss-theme="dark"]` and the
`prefers-color-scheme: dark` block, so the tile follows the scheme with nothing per-screen.

**Three rules, each of which exists because its absence shipped.**

1. **`aria-hidden="true"` on the tile.** The glyph is decorative; the section name is in the
   heading beside it. Without it a screen reader announces an unnamed graphic.
2. **The ink comes from CSS, not from the markup's paint attribute.** A CSS declaration beats an
   SVG presentation attribute at any specificity, so the component sets `fill: currentColor` on
   every paintable child (`path`, `circle`, `rect`, `polyline`, `polygon`, `line`) and `stroke:
   currentColor` only on `[stroke]`. The narrowing is deliberate: a filled glyph that declares no
   stroke gains one at the initial `stroke-width: 1` and visibly thickens. Change the attribute in
   the markup as well, so it does not name a colour it no longer paints — but the CSS is what makes
   it true.
3. **`fill` must be set on the elements, not inherited.** An `<svg fill="none">` root sets an
   inherited CSS property at zero specificity, so a child that declares no fill of its own inherits
   `none` and paints nothing.

**NEVER PUT `!important` IN A PRESENTATION ATTRIBUTE.** `/order/view` carried
`fill="rgba(255, 174, 189, 0.41) !important"` on a `<circle>`. `!important` is a CSS *declaration*
keyword and is not part of the `<color>` grammar an attribute accepts, so the whole value is
invalid, the attribute is dropped, and — by rule 3 — the element paints nothing at all rather than
falling back to black. One tag away, in the `style` ATTRIBUTE of the wrapping `<div>`, the same two
words are valid and that tile did paint, so a reader "fixing" the obvious one would have changed
the one that worked. Nothing in the suite could see it: this project's contrast instrument is a
text-node compositing walk, and a glyph has no text node.
`OrderScreenIconBadgeTest::test_no_view_voids_an_svg_presentation_attribute_with_important` is now a
default-deny census over every Blade file in `resources/views`, in all six SVG paint attributes.

Measured ink-on-tile, computed from the declared tokens by that test rather than quoted:

| | light | dark |
|---|---|---|
| `--info` | `#3f3a8f` on `#f0eefb` — **8.28:1** | `#b6b1ef` on `#1d1b3d` — **8.25:1** |
| `--danger` | `#8c1d17` on `#fdeeee` — **8.09:1** | `#f3a9a4` on `#2c1413` — **9.06:1** |

WCAG 1.4.11 does **not** apply to these glyphs — they are `aria-hidden` and carry no information —
so the figures are a design floor rather than a success criterion. They are computed anyway because
a tile whose ink does not follow the scheme is a visible defect whether or not a criterion names it,
and because a number nobody computes is how a hard-coded `#E8F8FF` survived a dark-mode sweep: the
tile is its own background, so the glyph on it never failed a check while the pale square sat on a
`#262b33` surface. The tile against the page surface is deliberately 1.15:1 to 1.21:1 — it is a
tint, not a boundary.

**Not measured in a browser.** Both screens were checked by source census and by arithmetic over the
stylesheet. No capture was taken and no human has looked at them; visual acceptance is outstanding.

### Choosing between the two table systems, and the third option

`docs/design-system/README.md` already records `.ss-dt-card-body table.dataTable` versus
`.ss-table` / `.ss-table--stack`, and the COLUMN-vs-LABEL/VALUE rule for which takes `--stack`.
Two further facts, both measured on 2026-12-06:

- **`.ss-table--stack` needs the table to be in the document at `DOMContentLoaded`.**
  `observeStackedTables()` runs once from `init()`, queries `.ss-table--stack` at that moment and
  observes only the subtrees of the tables it finds; there is no document-level observer. So a
  table injected later — an AJAX fragment loaded into a modal — is never labelled and never gets
  its `role` attributes, and `--stack` on one is **worse** than leaving it alone, because
  `display: block` destroys the implicit table semantics with nothing to restore them.
- **A label/value table in a narrow container wants `<dl class="ss-deflist">`, not a table class.**
  `.ss-deflist` is a two-column grid that collapses to one column below the breakpoint in pure CSS,
  so it reflows where a two-column table cannot, and `<dt>`/`<dd>` give the pairing that a `<th>`
  without `scope` did not. `/order/show` (the operator's bank-transfer approval modal) was
  converted on exactly these two grounds.

And a token that matches **no** selector is not a vehicle: `class="table datatable"` with a
lower-case `t` appeared on two views and nothing in `public/` matches `.datatable` — `custom.js`
selects `.dataTable`. Remove such a token rather than correcting its case, or simple-datatables
rebuilds a label/value table as a sortable column grid.

## The primary action is a different hue in each theme, on purpose (P2.5-C-03)

`--ss-brand` resolves to the logo's blue `#335da8` in light and to the cyan `#2ac3e5` in dark. That
is a **recorded disposition**, not a drift, and the two ends are the brand mark's own anchors: the
gradient's stops measure **218.5°** and **190.7°**, and the dark brand sits at **190.9° — within
0.2°** of the logo's cyan. Do not "fix" it by pinning one value:

- Pinning the light blue into dark measures **2.01:1 to 2.58:1** against the five dark grounds, so
  the button's boundary fails WCAG 1.4.11 on every one of them.
- The same-hue alternative is reachable only at `--ss-blue-400` or lighter — two steps lighter than
  the logo's blue, a **tint**, which cannot carry white ink (2.84:1) and has less margin than the
  cyan on both axes (4.53 / 5.83 against **6.15 / 7.92**).

So each theme takes the anchor its ground can carry. The pair, the refusal arithmetic and both
premises are ratcheted by `tests/Unit/Ui/BrandHuePairAcrossThemesTest`; the full costing is
`docs/development/phase-2.5/PHASE-2.5-C-03-BRAND-HUE-DISPOSITION-2026-12-06.md`. If you lighten a
dark surface token, that test tells you whether the disposition still holds.

## The focus ring on the host's form controls (a11y sheet §4)

`public/css/store-syria-a11y.css` §1 restores a ring with `*:focus-visible`, which has no selector
hole — but the vendored WorkDo theme suppresses the outline on `.form-control`, `.form-select`,
`.form-check-input`, `.form-range`, `.form-control-plaintext`, `.custom-select`, the dataTable
inputs, `.btn-close` and the Choices.js trio at **(0,2,0)**, which beats §1's (0,1,0) whatever the
load order. What the theme leaves instead fails in dark: a focused field's border takes
`var(--theme-color)`, the merchant's own colour, and **six of the host's ten swatches plus the
design-system default `#335da8` (2.41:1)** are under 3:1 against the field's `#22242c`; the select
and checkbox take a fixed `#51459d` at **1.82:1**; the 25%-alpha glow composites to **1.15:1**. In
light the same border reads 7.81:1, so one scheme looked correct.

§4 restores the design system's ring on those controls — **outline only**, never a resolved
background or shadow, because P2.5-WAVE-31 proved that writing resolved properties over the host's
state rules from the last-loaded sheet cancels them. The ring stays single-tone: at a positive
`outline-offset` it is painted outside the border edge, so its adjacent colour is the field's parent
surface (4.44:1 light on the white card, 7.60:1 dark), never the merchant's colour.

If you add a control, do not put a completeness claim in a comment:
`tests/Unit/Ui/MerchantFocusRingPaintsOnFormControlsTest` enumerates every focus-outline suppression
in the four theme sheets and fails if one is neither restored nor declared with its arithmetic.
