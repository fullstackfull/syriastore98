# The storefront had no Arabic typeface, in any of its three themes

**Measured and repaired 2026-12-16.** Branch `lane/premium-storefront`. The machine-readable
record of all twelve surfaces is `measurements.json` (`P2.5-G-03`'s rule, enforced for this tree by
`EvidenceRecordsAcrossPhasesTest`, which this directory tripped on arrival — *"0 findings" is
evidenced, not attested*). The captures were renamed to the coverage matrix's declared storefront
convention rather than given a fifth parser; `PHASE-03-COVERAGE-MATRIX.md` therefore reads them, at
**1,200 captures, 0 unparsed, 0 undeclared**. Server:
`PORT=8319 APP_ENV=local docs/development/phase-2.5/tools/serve-dev.sh`, **`APP_DEBUG=false`**,
fixture rebuilt by the recipe in `docs/development/phase-3/tools/seed-storefront-fixture.php`.
Every capture was checked for `.phpdebugbar` and the count is **0 of 48**.

---

## 1. This is an existing owner decision arriving at the surface it named

`docs/design-system/TYPOGRAPHY-DECISION.md` is the owner's decision of 2026-11-04: IBM Plex Sans
Arabic, self-hosted, both scripts, **no runtime Google Fonts**. Its own §4 delivery table lists the
surfaces that still linked an external font host when it was written, and one row is this one:

| view | host | phase |
|---|---|---|
| `front_end/layouts/app` | Google Fonts (Poppins) | **03 (storefront). Out of this phase.** |

So nothing here is a new typographic decision. It is the storefront arm of a decision already
taken, and the row saying it was outstanding is in the decision document itself.

---

## 2. Why four milestones of browser harnesses could not see it

Every Phase 03 instrument reads **computed style**, and `getComputedStyle(el).fontFamily` returns
the **declared stack** — the list the author wrote. It reads identically whether the first family
covers the text or the glyphs fall through the entire stack to the device's generic `sans-serif`.
A screenshot of a fallback face also looks like a screenshot of a face, and axe has no rule for it.

The only thing that distinguishes them is the renderer's own report.
`docs/development/phase-3/tools/verify-storefront-typeface.cjs` asks for it through CDP's
`CSS.getPlatformFontsForNode`, and classifies each glyph run against the families **that element
itself declares** — a safe set, so a family this container happens to have installed is reported
exactly as loudly as one it does not. The finding is *"the product does not say what paints this"*,
not *"this machine painted it badly"*.

---

## 3. Before — 32 page loads, 0 failed, 0 premise failures

4 storefronts (`damascus-textiles` stylique, `p3fixt-homs-tech` techzonix,
`p3fixt-latakia-green` greentic, `p3fixt-no-theme` the empty-`theme_id` fallback)
× 2 locales × 4 routes (`/home`, `/product-list`, `/cart`, `/login`). Full record: `before.json`.

| | in a declared family | UNDECLARED |
|---|---|---|
| **Arabic glyphs** | 168 | **3,048** |
| **Latin glyphs** | 15,730 | **17,703** |

| theme | undeclared Arabic | undeclared Latin | what actually painted |
|---|---|---|---|
| stylique | 1,047 | **9,477** | `DejaVu Sans`/`Liberation Sans` for Arabic, `Liberation Sans` for Latin |
| techzonix | 703 | 0 | `DejaVu Sans` for Arabic; Latin from the **operating system's** Inter |
| greentic | 381 | 0 | `DejaVu Sans` for Arabic; Latin from Google's Poppins |
| fallback (no `theme_id`) | 917 | 8,226 | serves stylique's assets, so stylique's state |

The undeclared glyphs split by the family that painted them: Latin **17,703** in
`Liberation Sans`; Arabic **2,790** in `DejaVu Sans` and **258** in `Liberation Sans` — the second
figure being Latin-covered characters (digits, punctuation) inside nodes whose text is Arabic, which
is why the per-theme family sets below are not single-valued.

Three separate facts, each true before this change:

1. **No theme declared an Arabic typeface at all.** `Roboto`, `Inter` and `Poppins` cover no
   Arabic, so every Arabic glyph fell through to the device's generic `sans-serif` — `DejaVu Sans`
   here, Tahoma on Windows, Geeza Pro on macOS, Noto Naskh on Android. The Arabic half of a
   bilingual storefront had no typeface, which is the same state
   `TYPOGRAPHY-DECISION.md` §1 measured for the merchant admin before the owner decided this.
2. **stylique's Latin was undeclared too.** It names `Roboto` in its Tailwind config
   (`themes/stylique/assets/js/custom.js`), nothing on any page loads Roboto, and 9,477 glyphs came
   out as `Liberation Sans`.
3. **Three of the four layouts fetched a family none of their own rules names.** All four carried
   the identical Google Fonts Poppins link; a comment-stripped census of `themes/` and
   `resources/views/front_end/` finds **exactly one** declaration of `Poppins` in the whole
   storefront, and it is greentic's.

---

## 4. The mechanism was chosen by measurement, and the elegant one was refuted

The attractive fix is a **`unicode-range` graft**: declare an Arabic-only `@font-face` under the
family name the theme already uses, so every element naming it gets Arabic with no cascade work and
no stack edits. Probed in Chromium on one document, both arms — `probe-05-unicode-range-graft.*`
(the control is the identical document with the two `@font-face` blocks removed):

| element | no graft | with graft |
|---|---|---|
| `#a` Latin, family `Inter` | **`Inter`** (the system copy) | **`Liberation Sans`** |
| `#b` Arabic, family `Inter` | `DejaVu Sans` | **`IBM Plex Sans Arabic`** |

A family that has any `@font-face` rule no longer admits the local font of that name, so the graft
supplies the Arabic **and takes the Latin away** — on exactly the devices that have the face, i.e.
invisibly on a container that has neither Roboto nor Poppins installed.

> **AND IT FAILS SILENTLY IN THE SAFE DIRECTION FIRST, WHICH IS WHAT MAKES IT DANGEROUS.** The
> first run of this probe pointed at a `woff2` that was not there, and `#a` read `Inter` — when the
> grafted face does not LOAD, the system font is not suppressed. So a graft would look correct in
> any environment where the font 404s and break Latin only where it works. That reading was a
> broken path, not a result, and it is recorded because it is the shape of a false pass.

**The stack append was chosen instead**, and a census established that it is sufficient rather than
assuming it: on every page of every theme **exactly one** computed font stack carries Arabic text,
and it is the theme's own body family (`probe-04-one-stack-carries-arabic.txt` — the other stacks
on the page are two Font Awesome icon families and one `Segoe UI` element, none of which carries
Arabic). Appending a family cannot suppress anything, because it declares no face.

---

## 5. The change

Five declaration sites, each keeping the theme's own Latin family **first** so per-glyph fallback
leaves Latin where it was and sends Arabic to the companion:

| site | before | after |
|---|---|---|
| `themes/stylique/assets/js/custom.js` (Tailwind `sans`) | `Roboto` | `Roboto`, then the self-hosted family |
| `themes/techzonix/assets/css/main-style.css` (`body`) | `Inter` | `Inter`, then the self-hosted family |
| `themes/greentic/assets/css/main-style.css` (`body`) | `Poppins` | `Poppins`, then the self-hosted family |
| `themes/techzonix/views/front_end/layouts/app.blade.php` (Tailwind `font-inter`) | `Inter` | `Inter`, then the self-hosted family |
| the three storefront ticket editors (`content_style`) | `Inter` | `@font-face` + `Inter`, then the family |

**The fourth site was found by the census, not by reading** — it is the only font declaration in a
*layout* rather than a stylesheet or a theme's `custom.js`. `font-inter` is used **0 times** in any
first-party storefront source today, so it is dead; the family was appended rather than the
declaration deleted or exempted, because the day somebody writes `class="font-inter"` the Arabic on
that element would fall back again, from a one-word addition nobody would think to check.

**The editor is the one site where naming the family would have been a no-op.** TinyMCE renders into
an iframe, which inherits none of the host page's stylesheets, so the eight faces
`store-syria-ds.css` already puts on every storefront page are not available inside it. The faces
are therefore declared inline, Arabic subsets only, by absolute URL.

**No new asset and no new request on an English page.** `store-syria-ds.css` is already linked by
every storefront layout (through `front_end.partials.appearance`), so its eight self-hosted faces
were on the page all along and used for nothing; `unicode-range` keeps an English session on the
Latin subsets. Three Google Fonts links were removed; **greentic's is kept**, because that theme
really does render in Poppins and dropping its only delivered face to tidy up a request would be
changing a theme's identity on a performance argument nobody made.

---

## 6. After — the same 32 loads, and what the numbers had to show to be believed

`after.json`, `probe-02-after-transcript.txt`:

| | in a declared family | UNDECLARED |
|---|---|---|
| **Arabic glyphs** | 3,086 | **0** |
| **Latin glyphs** | 33,434 | **0** |

**The falsifiable half.** Appending a family must change the Arabic and must not touch the Latin of
the two themes whose Latin face was already delivered. Latin family set, per row, before → after:

| theme | rows | Latin family |
|---|---|---|
| techzonix | 8 of 8 | `Inter` → **`Inter`** |
| greentic | 8 of 8 | `Poppins` → **`Poppins`** |
| stylique | 8 of 8 | `Liberation Sans` → **`IBM Plex Sans Arabic`** (the declared repair) |
| fallback | 8 of 8 | `Liberation Sans` → **`IBM Plex Sans Arabic`** (the same, via stylique) |

And the pixel diff over all **48 captures** (`pixel-diff.json`, `before-shots/`, `after-shots/`,
1440×1100 at `deviceScaleFactor: 2`) agrees from the other direction:

| theme | English captures | Arabic captures |
|---|---|---|
| techzonix | **0.00 %** on all 6 | 0.04 – 0.71 % |
| greentic | **0.00 %** on all 6 | 0.01 – 0.72 % |
| stylique | 1.05 – 1.92 % | 0.91 – 2.04 % |
| fallback | 1.05 – 2.00 % | 0.91 – 2.18 % |

Twelve captures at exactly **zero** is the result that could have refuted the claim and did not:
removing techzonix's Google Fonts link and appending a family to its stack changed not one pixel of
its English rendering, and only its Arabic moved. stylique and the fallback change in **both**
locales, which is said rather than implied — that is the repair of fact 2 above, a theme whose
Latin was being painted by a face the product never chose.

---

## 7. The editor, verified end to end rather than at source

`probe-03-editor-iframe.txt`: signs in as a fixture shopper, fetches the real AJAX partial, reads
the `content_style` the **server** rendered, checks every `url()` it emitted, and puts that exact
CSS in an iframe the way TinyMCE does:

```
add-ticket (ajax) status 200
  asset /fonts/store-syria/ibm-plex-sans-arabic-arabic-400.woff2 -> HTTP 200 font/woff2
  asset /fonts/store-syria/ibm-plex-sans-arabic-arabic-700.woff2 -> HTTP 200 font/woff2
  IFRAME ARABIC RASTERISED BY: IBM Plex Sans Arabic (43 glyphs), Inter (8 glyphs)
```

**What this does not prove, stated rather than left implicit:** that TinyMCE itself inserts
`content_style` into its iframe. That is documented library behaviour and is not measured here —
the editor could not be driven in this fixture because `AccountProfileController::add_support_ticket`
returns the form as JSON for a modal, and on that page `jQuery`, `bootstrap`, `Swiper` and
`notifier` are all undefined under `artisan serve` (four pre-existing 404s, unrelated to this
change), so `tinymce.init` never runs. Everything up to and including the CSS doing its job in an
iframe is measured.

---

## 8. Regression cover

`tests/Unit/Ui/StorefrontArabicTypefaceTest.php` — **8 tests, 468 assertions.** Every assertion
reads source with comments stripped, which here is load-bearing rather than boilerplate: this
change's own comments spell out `Poppins`, `Roboto`, `IBM Plex Sans Arabic` and
`fonts.googleapis.com`, the four strings being censused.

`tests/Support/bin/mutate-p03-arabic-typeface.py` — **13 mutations, all 13 caught**, over a
**clean-source baseline of 8 passed / 468 assertions** taken first. All four runs are committed:
`probe-06-mutation-battery.txt` (run 1), `probe-07-mutation-battery-run3-one-survivor.txt` and
`probe-08-mutation-battery-run4-all-caught.txt`. Run 2's score was an artefact and is described
rather than kept, because a transcript reading *ALL CAUGHT* over a test that could not pass is the
one thing in this package a reader should not be able to quote.

### 8.1 The editor case failed this battery three times, each differently

It is the most instructive thing in the package, so all three readings are kept.

**Run 1 — two mutations SURVIVED, and they were real.** The case asserted only that the view
*contains* the family somewhere, and the family legitimately appears twice in that view: in the
`@font-face` descriptor and in the body rule. Removing it from the **body rule** left the string in
the file, the case green, and the shopper's Arabic falling back exactly as before. A substring
assertion over a whole file cannot tell two roles of one string apart.

**Run 2 — all 13 CAUGHT, and the score was worthless.** The repair wrote the body-rule pattern as
`{body \{ font-family:[^}]*…}` — a `{…}`-delimited pattern whose character class holds a **bare
`}`**. PHP's bracket delimiters count `{`/`}` nesting and know nothing of character classes, so the
pattern ended at that brace: `preg_match()` raised *Unknown modifier `]`* and returned **false**,
which `assertMatchesRegularExpression` reads as "no match". **The assertion was red on correct
source**, so every mutation of that view was red too and read as CAUGHT. The subject is CSS, which
is made of braces; all three patterns now use `~`. It was found by the required `tests/Unit/Ui`
slice, not by the battery.

> **The control that would have caught it is a clean-source baseline, and the shared `mutate.py`
> runner takes none** — it applies a mutation, runs the filtered case and reads red as CAUGHT, so
> "all caught" from that runner is consistent with a test that can never pass. **Every battery in
> this repository inherits that gap.** This script now runs the whole test on unmutated source
> first and refuses to mutate unless it is green; the shared runner is reported, not patched here,
> because changing it would redden any battery whose subject is red for an unrelated reason and
> this lane cannot verify that.

**Run 3 — with a working pattern, one mutation SURVIVED, and only the baseline made it visible.**
Renaming the **400-weight** `@font-face` to a family nothing hosts left the 700-weight one naming
the real family, so a presence check still passed: the shopper's Arabic **body** text would fall
back while headings rendered correctly — the partial failure a presence check cannot see. The case
now **counts**: every `@font-face` the editor declares must name the family, and both weights must
point at a self-hosted subset. **Run 4: baseline green, 13 of 13 caught.**

The order mutation is the other one worth reading: declaring the Arabic family **first** leaves
every presence assertion green while silently re-setting all three themes' Latin in one family,
erasing the difference between three themes a merchant chooses between. Only the order case sees
it, which is why it exists separately.

---

## 9. What this does not claim

- **Not a human typographic review.** Whether the Arabic *reads* well — proportion, weight, the way
  this face sets Syrian commercial vocabulary — is a native-speaker judgement. `P03-D-03` carries it
  as an owner item and it is not discharged by any figure here.
- **Not a production measurement.** `artisan serve` on `127.0.0.1`, SQLite fixture, no CDN, no
  HTTP/2, the Tailwind JIT compiling in the browser.
- **One external font request remains on the storefront**, greentic's, deliberately (§5). The
  owner's no-runtime-Google-Fonts requirement is met on three of four layouts; closing the fourth
  means either self-hosting Poppins or changing greentic's Latin identity, and neither is an
  engineering call.
- **The `font-inter` utility is dead today.** It is covered rather than removed; removing a
  declaration a theme ships is a product decision.
