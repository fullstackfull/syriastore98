# Storefront landmarks and heading order — the slice M2 left owed

**2026-12-01.** `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §4.2 records four axe **best-practice** rules
as "pre-existing, **still owed**", with the note that they "need landmark and heading restructuring
across three vendored themes, which changes document semantics on every page and is its own slice
with its own verification — not an M2-E tail". This is that slice.

Everything below was executed in this container. Nothing is quoted from the earlier record.

---

## 1. The first finding is a correction to the brief

The record names four rules and 154 nodes. Measured before any change was made:

| rule | M2 recorded | measured 2026-12-01, before | measured after |
|---|---|---|---|
| `region` | 119 | **96** | **0** |
| `heading-order` | 17 | **144** | **0** |
| `landmark-unique` | 12 | **0 — already clean** | **0** |
| `landmark-one-main` | 6 | **0 — already clean** | **0** |

**Two of the four were already satisfied and nobody had re-measured.** That is the measurement, and
it stands on its own; what follows is an ATTRIBUTION and is marked as one, because this lane did not
re-render the old tree.

`landmark-one-main` fires when a document has no main landmark *or* more than one. All four copies of
`front_end/layouts/app.blade.php` carry a note saying that **GAP-095** added `<main id="ss-main">`
because `@yield('content')` *"sat directly in `<body>` in all four layout copies, so the skip link
had no target and a screen reader's landmark list was empty"* — a document with no main is exactly
what that rule fires on, so GAP-095 is the obvious cause. **Read off that note, not measured.**

**For `landmark-unique` there is no attribution at all** and none is offered. It measured 12 then and
0 now; which change closed it is unknown, and guessing would be the kind of plausible story this
project keeps catching. What is measured is that it is 0 before this slice's changes and 0 after.

The two live counts also differ from the record, in both directions, because the matrix itself grew:
M2 swept **4 routes / 160 loads**, and `verify-a11y-matrix.cjs` now sweeps **6 routes / 232 loads**
(product detail discovered per store, plus `/checkout`). A node count is not portable across a
change of denominator, which is why the before/after pair here was taken with one instrument on one
fixture rather than compared against the recorded figure.

## 2. The instrument, and the setting it ran under

```
SS_AXE_PATH=<axe-core 4.10.2>/axe.min.js SS_P3_PORT=8947 \
  node docs/development/phase-3/tools/verify-a11y-matrix.cjs \
       --rule region,heading-order,landmark-unique,landmark-one-main
```

- **`APP_DEBUG=false`**, asserted by `serve-dev.sh`, which prints the setting it used. With the
  debug bar on, a measurement harness reads `span.phpdebugbar-badge` as product markup; the control
  is the setting, never subtracting a constant.
- **232 page loads**, 5 stores × 2 locales × 4 appearance states × (4 fixed routes + product detail
  + `/checkout`). Every load rendered the appearance and text direction it was asked for — the
  harness reads both back and refuses to report a sweep of a state that never applied.
- `--rule` now takes a **comma-separated list**. It took one id, which would have meant four full
  sweeps of a hand-rebuilt fixture to get one before/after reading, with no guarantee that sweep 1
  and sweep 4 described the same database. axe's `runOnly` already accepts an array; all four counts
  now come from one `axe.run` on one render. A rule that fires nowhere is printed as **clean**
  rather than omitted, because an absent row reads the same whether a rule was clean or never ran.

Raw output: [`axe-4rules-before.txt`](axe-4rules-before.txt), [`axe-4rules-after.txt`](axe-4rules-after.txt).

The after run reports it in the harness's own words, which is the line that matters because a clean
rule is otherwise **absent from the table rather than printed as zero**:

```
  232 page load(s) over 40 store/locale/appearance combinations
  every load rendered the appearance and text direction it was asked for
  AXE-CORE, rules region,heading-order,landmark-unique,landmark-one-main
    asked for 4 rule(s); 0 produced findings, 4 clean: region heading-order landmark-unique landmark-one-main
    no violations of the rules axe can automate.
```

## 3. What the two live rules actually were

Read off the offending nodes with a detail probe, not inferred from the counts.

### `region` — 96 nodes, the announcement bar

`techzonix` and `greentic` include `front_end/partison/announcement.blade.php` from `<body>`,
between the skip link and the site header. Its root was a plain `div`, so everything inside it was
page content belonging to no landmark; axe reports the first content-bearing descendant (`> p` in
techzonix, the contact-info block in greentic).

One node on **every load of every route** for those two themes: 2 themes × 2 locales × 4 states ×
6 routes = **96**, exactly. `stylique` ships no announcement partial, which is why its three stores
were clean and the figure is 96 rather than 240.

**The fix is a named `section`**, giving role `region`. The alternatives were rejected on the record
and the reasoning is in the Blade file beside the change:

- `aside` → `complementary` needs no accessible name, but announces the bar as tangential *content*.
  It carries the shipping promise, the language switcher and the currency switcher: site chrome.
- `header` → `banner`. The header partial below it already is one, and two unnamed banners is the
  `landmark-unique` rule, which this slice measured at **0** and must not introduce.
- **Moving it inside the real header** is the most accurate semantics and was **not done.** That
  header is `sticky top-0`, so the bar would begin sticking to the viewport — a visible behaviour
  change, which this slice is not authorised to make. Recorded here rather than silently skipped.

`Announcements` already exists in `resources/lang/en.json` and `ar.json` (الإعلانات), so **no new
string was introduced**; both directions were checked on the running server. The other 14 locales
fall back to the key, as they do for most of this file's strings — the 16-locale translation-quality
pass is a separate, out-of-scope item.

### `heading-order` — 144 nodes, the footer column titles

All three footers opened their columns with `h4`, and the heading immediately before them is the
page's last `h2`. h2 → h4 skips h3.

By route: `/cart` 40, `/checkout` 40, `/login` 40, `/home` 16, `/product-list` 8,
`/product/{slug}` 0. The 40s are every store × locale × state; `/home` is 16 because on
**stylique**'s home the last content heading is already an h3, so h3 → h4 is legal there. That is
why the fix could not be "insert an h3 somewhere": the defect is the footer's own rank, and it is
visible only where the preceding heading happens to be an h2.

**The fix is h2 for every footer column title**, in all three themes.

## 4. Neither re-tagging paints anything, and that was measured

The argument is that Tailwind's preflight resets every heading to `font-size: inherit` /
`font-weight: inherit`, the storefront loads the runtime JIT CDN, and the three theme stylesheets
declare no h2 or h4 rule at all (only h6) — so the size comes entirely from the utility classes,
which the change does not touch.

That is an argument. `tools/measure-footer-heading-boxes.cjs` is the measurement:

```
  33 element measurements compared   (3 stores × 3 viewports: 1440, 1024, 390)
     27 footer headings + 6 announcement bars
  30 with a changed TAG   (24 headings h4→h2, 6 bars div→section)
   0 differing in x, y, width, height, font-size, font-weight, line-height,
     margin-top, margin-bottom, colour, display, position or background-colour
```

**Both of this slice's re-taggings are in that figure, not just the headings.** `div` → `section`
is the other one, and it had the same claim attached to it — `display`, `position` and
`background-colour` are recorded for exactly that element, because `relative z-20` under a
`sticky top-0` header is what a tag change could plausibly disturb. It does not.

[`footer-heading-boxes-before.json`](footer-heading-boxes-before.json) ·
[`footer-heading-boxes-after.json`](footer-heading-boxes-after.json)

The "before" state was produced by flipping the three footers back **with their mtimes preserved and
`view:clear` run in both directions**. Blade recompiles only when the source is newer than the
compiled file, so a naive copy-and-restore renders the *previous* version and reverses the result.

Headings are keyed by their own **text**, not by index: the rank change reorders nothing, but a
future edit might, and an index-keyed comparison would report a reorder as a move.

## 5. What the ratchet is, and the trap it walked into

`tests/Unit/Ui/StorefrontLandmarkAndHeadingOrderTest` — 11 tests, source census over five Blade
files. The sweep needs a seeded five-store fixture, a dev server and a browser, so it does not run
in CI; three things rot invisibly without the test:

1. **The three-copy problem.** Each theme ships its own `partison/`, so a footer fix is three edits
   and a rendered test only ever sees the theme that rendered.
2. **A fix by deletion.** Dropping the announcement include would take `region` to zero by removing
   the bar from the product. The include is asserted.
3. **The rank creeping back**, which §4 shows is invisible to every pixel comparison and every human
   reviewer.

[`mutation-run.txt`](mutation-run.txt) — `tests/Support/bin/mutate-storefront-landmarks.py`, **13 mutants, 12 CAUGHT and 1 declared
survivor, all as declared** — one per way the defect returns: each footer rank independently, a
heading that keeps its rank but loses its size class, each announcement root back to a bare
container, the `aria-label` removed, the `aria-label` hard-coded in English, the bar promoted to a
second banner, the include deleted from a layout, the `footer` element itself removed (the premise),
and the themeless store losing its catalogue again.

**The comment trap arrived inside this slice, in its own tooling.** The notes added to the Blade
files originally quoted the tags they describe. The script measuring §4's bounding boxes flipped
`h2` back to `h4` with a regex and reported **three** matches in a file holding **one** real
heading: the explanatory comment above it carried the other two. The test was never at risk — it
strips `{{-- --}}` before counting — but no file should depend on every future census doing that, so
the comments now say `h2` rather than the angle-bracketed form, and one mutation asserts in the
direction that matters: a comment quoting the old tag must **not** break the census (declared
`survives`, with the reasoning beside it rather than filed among unexplained survivors).

## 6. Did the new landmark break anything else? Probed, not argued

A new landmark can fail rules the four-rule sweep never asks about —
`landmark-complementary-is-top-level`, `landmark-banner-is-top-level`,
`landmark-contentinfo-is-top-level`, `landmark-no-duplicate-*`, and the rest of axe's landmark
family. "The `section` is top-level in `body`, so it cannot fail those" is an argument, so the
**whole `best-practice` tag** was run instead, over 8 loads covering all three themes and all five
stores' renders (`/home`, `/cart`, `/login`, `/checkout`):

```
  8 load(s), axe tag best-practice, ALL rules in it
    image-redundant-alt                   3 node(s)  1 page(s)
```

**Not one landmark rule fires, and neither do `region` or `heading-order`.** The single finding is
`image-redundant-alt` on greentic's home — three category tiles whose `alt` repeats the caption
beside them (`alt="Herbs"` on a placeholder image). It is **pre-existing** (those categories predate
this lane), **not named in the M2 §4.2 table**, and **not fixed here**: it is outside this slice's
four rules, and 3 nodes over 8 loads is a FLOOR, not a count — a matrix sweep would be needed before
anyone quotes a number for it.

## 7. What this slice did NOT do
- **Zero violations is not an accessibility pass.** axe automates roughly a third of WCAG. Keyboard
  order, focus management, whether alt text is meaningful and whether a label describes its control
  all still need a person, and **human visual acceptance is the owner's** — no measurement here
  substitutes for it.
- `front_end/payment/nmi-payment.blade.php` still disables zoom (a real WCAG 1.4.4 failure, pinned
  in `ViewportAllowsZoomTest::OUT_OF_PHASE`) and the Arabic `Logout` key still reads `إغلاق`
  ("Close"). Both are deliberately out of this slice's scope and are noted, not taken.
