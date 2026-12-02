# Phase 03 — performance targets, set after the baseline

**Date:** 2026-12-01 · **Branch:** `wk/store` · **Requirement:** `P03-E-02`

`P03-E-02`'s acceptance criterion is one sentence and it is a warning, not a formality:

> "Performance targets are set after M1's baseline. **A target invented before a measurement is a
> wish.**"

The baselines were measured. The targets were never written down. `grep` for `target` across M1, M2,
M7 and the final report returns only link targets, and `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §4.4
judges the storefront against **Google's generic "good" thresholds** — which is a borrowed
threshold, not a target this project set after looking at its own numbers. This file is the missing
step.

It sets targets for **LCP, CLS, accessibility and rendering correctness**, and it states plainly
that **INP is deferred, to which phase, and why** (§4).

---

## 1. The baselines these targets are set against

Every figure below is quoted from the document that measured it. Nothing here is re-measured and
nothing is rounded in this project's favour.

| source | loads | what it measured | LCP | CLS |
|---|---|---|---|---|
| `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §4.4 | 80 | storefront, 4 themes × {en,ar} × {light,dark}, 4 routes | p75 **380–660 ms**, max **1456 ms** (stylique) | p75 **0.0772–0.0845** |
| `PHASE-03-M7-INTEGRATION.md` §7 | 44 | public platform site + docs, 11 surfaces × {en,ar} × {light,dark} | worst **224 ms** | worst **0.0234** |

Per-theme storefront detail, as M2 recorded it:

| theme | LCP p75 | LCP max | CLS p75 | CLS max |
|---|---|---|---|---|
| techzonix | 380–400 ms | 428 ms | 0.0778 | 0.0778 |
| stylique (fallback) | 428–488 ms | 520 ms | 0.0833 | 0.0836 |
| stylique | 620–656 ms | **1456 ms** | 0.0836 | 0.0845 |
| greentic | 608–660 ms | 672 ms | 0.0772 | 0.0772 |

**WHAT THESE NUMBERS ARE NOT, AND THE TARGETS INHERIT EVERY ONE OF THESE CAVEATS.** M2 states them
and they are repeated here rather than cited, because a target quoted without them is the "wish" the
acceptance criterion forbids:

- `php artisan serve` on `127.0.0.1`: no network latency, no TLS, no CDN, no HTTP/2, no opcache.
- A fixture database, not production data volumes.
- `tailwind.js` compiling **in the browser at runtime** — the runtime JIT CDN that every storefront
  layout loads, which injects 270–294 rules inline on every page load.
- **The gap to production is not estimable from here.** M2 says so, and setting a production target
  from a localhost figure would be inventing the thing this requirement exists to prevent.

So the targets below are **lab regression targets on this harness**, and §5 says what would have to
exist before any of them could be restated as a production commitment.

---

## 2. The targets

Set against the measured baseline, on the harness that measured it
(`docs/development/phase-3/tools/verify-performance-a11y.cjs`), at 1440×900, both locales, both
appearances.

| # | metric | target | why this number |
|---|---|---|---|
| **T1** | storefront **LCP p75**, per theme | **≤ 900 ms** | The worst measured p75 is 660 ms (greentic/stylique). 900 ms is that figure with headroom for the two surfaces added in `P03-A-03` and for fixture growth, and it is still far inside Google's 2500 ms "good" band. A target at 660 ms would fail on noise; one at 2500 ms would not detect a 4× regression. |
| **T2** | storefront **LCP max**, any single load | **≤ 1800 ms** | The measured max is 1456 ms, on stylique, and it is a real outlier rather than noise. 1800 ms holds that outlier without blessing a new one. **This target is deliberately above a figure the project has already measured** — see §3, which is the honest reading of it. |
| **T3** | storefront **CLS p75**, per theme | **≤ 0.10** | The measured range is 0.0772–0.0845, so the whole baseline already sits under 0.10 — and unlike the LCP figures, CLS is **layout**, which localhost does not flatter. This is the one metric where the lab figure is a fair proxy for the field, so Google's "good" boundary is adopted on purpose rather than borrowed by default. |
| **T4** | storefront **CLS max**, any single load | **≤ 0.10** | The measured max is 0.0845. Same argument as T3; no separate allowance is needed because the spread is 0.0073. |
| **T5** | platform site + docs **LCP**, worst load | **≤ 600 ms** | The measured worst is 224 ms. These are near-static pages with no runtime Tailwind build, so the baseline is tight and the target can be. |
| **T6** | platform site + docs **CLS**, worst load | **≤ 0.05** | The measured worst is 0.0234. |
| **T7** | **accessibility** — axe-detectable WCAG 2.0/2.1 A and AA violations | **0 nodes**, every surface, every locale, every appearance | **MET as of 2026-12-02, and the word "every" is why it took three widenings to get here.** M2 reported 0 over 160 loads, but it scanned four routes. Extending the sweep to product detail and checkout (`P03-A-03`) found **104 nodes across 3 critical/serious rules — 72 on `/product/{slug}`, 32 on `/checkout`, 0 on the four M2 scanned**: `label` 48, `button-name` 32, `color-contrast` 24. So M2's 0 was true of its subset. Those 104 were fixed on 2026-12-01 leaving **8**, which were then found to be **one component failing on all three themes in two opposite appearance directions** rather than one theme's brand colour — 8 → 0 driven. The residual 8 were **measured as 0 on 2026-12-02** in the first **five-store, 232-load** run this project has been able to take, with a negative control that reproduces the defect. §2.1 carries the figure, the transcript and the one combination class the run does not cover. The four open `best-practice` rules (`region` 119, `heading-order` 17, `landmark-unique` 12, `landmark-one-main` 6) carry **no WCAG tag** and are explicitly **outside** T7 — see §3. |
| **T8** | **focus-indicator contrast** (WCAG 1.4.11 non-text) | **≥ 3.0:1** on the surface the ring is actually drawn on | **CURRENTLY FAILING.** The instrument already applies this floor. It is listed as a target because `P03-A-03`'s measurement found it violated on a large scale, and a target the project is failing has to be written down as such rather than omitted. (**The capitalised token is this document's convention and is asserted:** §2.1 carries the verdict and §2 the reasoning, so a reader who quotes §2 alone must still see the declaration. A case-insensitive check here was hollow -- deleting *'CURRENTLY FAILING'* from T7's row left the clause *'T7 is therefore still failing'* to satisfy it, which the mutation battery caught.) Current state: **104 findings** over 7 surfaces (re-measured 2026-12-01, **twice in one day, and both movements are corrections to the INSTRUMENT rather than regressions**: 144 -> 152 -> **104**. The harness read the computed style in the same tick as the Tab press, which is the START of a transition. The first correction settled only a stop whose ring looked ABSENT, which moved 8 stops out of `no-indicator` into this category and took `no-indicator` 48 -> **0**; the second found the artefact's third presentation -- an animating `outline` reads as the element's own `currentcolor` at `medium` width and offset 0, the CSS initial values, which is an ordinary opaque colour -- and raised a 400ms cap that sat BELOW stylique's declared `transition: all 0.5s`. The negative control reproduces 144 exactly with the settle off. Evidence, four runs and a control for every rule: `evidence/p03-a04-instrument-truth-2026-12-01/`, which supersedes `evidence/p03-a04-focus-transition-2026-12-01/`). **All 104 are owner decision `J15` / `GAP-300`** -- 76 on techzonix's purple bar, 12 on the checkout widget's white panel, 8 Swiper arrows, 8 on greentic's green bar. T8 is still being failed. |
| **T9** | **rendering correctness** — a capture renders the appearance, locale and direction it claims | **0 premise failures** | Not a performance number, but `P03-E-02` names "rendering correctness" and this is the measurable form of it. Both storefront harnesses assert the landed path, the theme, the direction and (for the keyboard harness) that the dark run really re-themed. Current state: **0 premise failures over 84 pages**. |

### 2.1 Current state — every figure DERIVED from a committed transcript

**THIS TABLE IS A RATCHET, NOT A SNAPSHOT.** `Phase03PerformanceTargetsTest` reads each named
transcript and asserts the figure beside it, in both directions: a figure that drifts from its
transcript reddens, and so does a transcript that moves while the figure stands still. It exists
because the first version of this document carried its T7 state twice and the two copies
disagreed (§3).

The three targets below are the ones whose state is **measurable from a committed run in this
repository**. T1–T6 need a dev server and a browser, so a run of them is dated evidence rather than
a standing figure, and they are deliberately not tabulated here.

| target | verdict | current figure | transcript it is read from |
|---|---|---|---|
| **T7** axe WCAG A/AA nodes | **MET** | **0** nodes over **232** page loads | `evidence/p03-a03-five-store-axe-2026-12-02/1-five-store-matrix-AFTER.txt` |
| **T8** focus-indicator contrast ≥ 3:1 | **FAILING** | **104** findings | `evidence/p03-a04-instrument-truth-2026-12-01/4-AFTER-every-rule-on.txt` |
| **T9** rendering correctness | **MET** | **0** premise failures over **84** pages | `evidence/p03-a04-instrument-truth-2026-12-01/4-AFTER-every-rule-on.txt` |

**T7'S 8 ARE NOW MEASURED AT 0, IN ONE FIVE-STORE RUN, WITH A NEGATIVE CONTROL.** The paragraph
this replaces said the 8 were *"believed closed and deliberately not written down as closed"*
because *"a clean `migrate:fresh --seed` + `seed-p2dev.php` + the phase-3 fixture creates no
stylique store with a catalogue, so there is no `/product/{slug}` to scan on that theme in a
reproducible environment"*, and closed with *"an inference is not a measurement and this target
stays FAILING until one exists"*. **That obstacle is gone and the measurement exists.** The
fixture's store set became reproducible on 2026-12-01 — the cause was `APP_ENV`, not the fixture
(`evidence/p03-fixture-store-set-2026-12-01/`) — so `damascus-textiles`, **stylique with 32
products**, now exists on a clean database.

Driven 2026-12-02, `APP_DEBUG=false`, axe-core 4.10.2, **232 page loads in a single run** over
**5 stores × 2 locales × 4 appearance states × (4 fixed routes + `/product/{discovered}` +
`/checkout`)**, no `SS_P3_STORES` filter and therefore no narrowed-run banner: **no violations of
the rules axe can automate**, and every load rendered the appearance and direction it was asked for.

**AND THE NEGATIVE CONTROL IS WHAT MAKES THE 0 WORTH ANYTHING.** stylique's one repaired
declaration was reverted and `damascus-textiles` re-scanned: `color-contrast` **4 nodes**, 2.64:1
`#f8796c` on `#ffffff`, in `en/light`, `en/auto/os-lt`, `ar/light`, `ar/auto/os-lt` —
`/product/{slug}=4` by route. The instrument still sees the defect in exactly the cells it used to.
The stylesheet was restored byte-for-byte (`git diff themes/` empty). **The control also explains
the 8, which nothing had:** one stylique store yields 4 nodes, and the published figure covered
**two** stylique stores (`damascus-textiles` and `aleppo-soap` both carry `theme_id = 'stylique'`).

**T7 IS MET OVER THE 232 LOADS AND ONE COMBINATION CLASS IS NOT IN THEM**, said here rather than
left to a reader: `p3fixt-no-theme` has no catalogue, so 8 of the 40 combinations yielded no product
link and product detail was not scanned on that store. The harness prints it under its own heading
as *"not a pass, a gap in this run"*. That store's catalogue is being handled by another lane; the
other four stores yielded a product route on all 32 of their combinations.

**AND A SECOND FLOOR ON THE SAME COMPONENT WAS MEASURED THE SAME DAY, WITH THE SAME COUNT OF 8 —
THE TWO ARE NOT THE SAME 8.** The active tab's 2px `border-color` is **WCAG 1.4.11 non-text
contrast** at a **3:1** floor, which axe's `color-contrast` rule does not measure at all. Measured
over 32 rows by `verify-non-text-contrast.cjs`, 0 premise failures: **8 of 32 below 3:1**, all
stylique, light arms only, 2.64:1 — the same declaration pair, the same cells, a different success
criterion. Repaired through the same `--brand-ink-on-surface` token with no brand colour and no fill touched,
and re-measured: **8 → 0 of 32, every arm 4.99–5.58:1, 0 premise failures**. T7 is unaffected
either way, because axe never counted the border at all —
`evidence/p03-a03-tab-border-non-text-2026-12-02/`.

**T1, T2, T5 and T6 are lab-harness targets only.** T3, T4, T7, T8 and T9 are properties of the
document and the stylesheet, so they transfer to production unchanged.

---

## 3. What these targets do not claim, said before anyone relies on them

**T2 IS ABOVE A MEASURED FIGURE AND THAT IS THE POINT OF STATING IT.** stylique's 1456 ms max is in
the baseline. A target of 1200 ms would be red the day it was written, which is how a target gets
quietly dropped. 1800 ms is set so the target is honest *and* enforceable, and the 1456 ms outlier is
recorded here as **an open question for Phase 04** rather than disposed of by a threshold. Nothing in
this file claims that outlier was investigated. It was not.

**T7 EXCLUDES FOUR AXE RULES, BY TAG AND NOT BY PREFERENCE.** `region`, `heading-order`,
`landmark-unique` and `landmark-one-main` carry `best-practice` and no WCAG 2.0/2.1 A or AA tag —
established in M2 by reading `axe.getRules()`, not by assuming. They remain **owed** and are tracked
on their own rows; they need landmark and heading restructuring across three vendored themes, which
changes document semantics on every page. Folding them into T7 would make a green target go red for
work nobody has scheduled; leaving them unmentioned would be the silent omission `P03-ACC-05`
forbids. They are therefore named here and excluded explicitly.

**T7 IS ALSO CURRENTLY FAILING, AND IT USED TO READ AS THE ONE TARGET ALREADY MET.** That is the
single most useful thing in this file: a target quoted from a subset measurement reads as an
achievement until somebody widens the sweep. The six named defects are in
`PHASE-03-BLOCKED-DISPOSITIONS.md` §2.1b — two unnamed buttons and an unlabelled input that
together make the product page's quantity stepper unoperable by a screen reader, two unlabelled
checkout inputs (one of them the bank-transfer receipt upload), and two light-mode contrast
failures. ~~**None is fixed**; measuring a surface is not the same slice as changing it.~~

> **THAT STRUCK-THROUGH SENTENCE WAS STALE WHEN THIS FILE WAS COMMITTED, AND IT CONTRADICTED §2's
> OWN T7 ROW IN THE SAME DOCUMENT.** Five of the six were fixed the same day — `label` 48 → 0 and
> `button-name` 32 → 0 — and §2 said so while §3 said the opposite. **The two halves of one
> document disagreed and nothing checked them**, which is precisely the duplicated-figure hazard
> `CLAUDE.md` §4 records and which this file was written to avoid for the baselines. It is
> corrected in place rather than deleted, and §2.1 now derives every current-state figure from a
> committed transcript, with `Phase03PerformanceTargetsTest` asserting the derivation in both
> directions. A target document that cannot go stale is the only kind worth setting targets in.

**T8 IS CURRENTLY FAILING AND IS WRITTEN DOWN FAILING.** The focus ring is a single fixed colour
(`--ss-focus-ring`, `#4f77c0`) drawn at `outline-offset: 2px`, so it lands on the **parent's**
background; the storefront has brand-coloured bars. This is a visual-design decision, not a
threshold question, and it is not fixed on this slice's authority.

**NO TARGET IS SET FOR PAGE WEIGHT, QUERY COUNT OR TIME TO FIRST BYTE.** `GAP-112` owns storefront
page weight and query count. Setting a number for them here, without a baseline measured the same
way, would be exactly the invented target this requirement prohibits.

---

## 4. INP — deferred, to Phase 05, and why

**INP has no measurement and this file does not invent one.**

Interaction to Next Paint is a **field** metric: it is the latency of real interactions across a real
person's whole session, at the 75th percentile of that person's interactions. M2 §4.4 and M7 §7 both
state it is not measured and cannot be in this setup, and they are right — a headless browser
clicking once is not a session.

M2's `click p75` column (**23–30 ms**) is the latency of one scripted click to the next paint. **It
is not INP, it is not a lower bound on INP, and it must not be quoted as either.** It is recorded
here only so that nobody later mistakes it for the missing measurement.

**THE DEFERRAL, STATED EXACTLY.**

| | |
|---|---|
| **What is deferred** | Setting and judging an INP target for the storefront and the platform site. |
| **Deferred to** | **Phase 05 (Marketing & Analytics)**, which is the phase that owns analytics and instrumentation. |
| **Why that phase** | INP requires **field instrumentation** — a real-user measurement collector on real traffic. There is none in this repository today, and the capability to collect, store and report per-session metrics is Phase 05's scope, not Phase 03's. Building a one-off collector inside Phase 03 would duplicate it. |
| **What is needed before a target can be set** | (1) A field collector reporting `event` and `interaction` timings from real sessions, with consent handled; (2) enough traffic for a p75 to mean anything; (3) a baseline from that collector. Then, and only then, an INP target. |
| **What this is NOT** | **This deferral is an engineering recommendation, not an owner decision.** `CLAUDE.md` §4.1 is explicit that "an engineering report deferring something is not one". The owner has taken no decision about INP. Until they do, `P03-E-02` carries this deferral as *recommended*, and the requirement is not dischargeable as complete on the strength of this file alone. |
| **And it is now IN FRONT OF the owner, which it was not** | **Raised 2026-12-01 as `J160`** in `docs/development/OWNER-DECISION-PACKAGE.md`. The gap this closes is the one `P03-ACC-05` exists to prevent and `PHASE-03-BLOCKED-DISPOSITIONS.md` §3 names in terms: *"eleven things are waiting on a person, and Phase 03 never put them in front of that person."* Writing a deferral into an engineering document and then recording that the requirement is blocked on an owner decision nobody asked for is that failure exactly, committed inside the document that describes it. |

---

## 5. What would have to change for these to become production targets

Stated so the limitation is actionable rather than decorative:

1. A **staging or production environment** measured the same way — TLS, HTTP/2, a CDN, opcache, MySQL
   and real data volumes.
2. A decision about `tailwind.js`. The storefront compiles Tailwind **in the browser at runtime**;
   that cost is in every LCP figure above and it is not a cost a production build has to carry. Until
   it is settled, a production LCP target would be a target against an architecture that may change.
3. The field collector in §4, which also supplies real LCP and CLS rather than lab figures.

Until those exist, the targets in §2 are regression targets on a named harness, and this document
says so in every place a reader might take them for more.

---

## 6. How to judge a change against these targets

```
# storefront: vitals + axe, both appearances, both locales
SS_P3_PORT=<a port nothing else is using> \
  node docs/development/phase-3/tools/verify-performance-a11y.cjs

# storefront: axe across 5 stores x 2 locales x 4 appearance states
SS_P3_PORT=<same port> node docs/development/phase-3/tools/verify-a11y-matrix.cjs

# focus indicators and tab order, 7 surfaces x 3 themes x 2 locales x 2 appearances
node tests/Support/bin/check-storefront-keyboard-live.cjs
```

**The port is a knob for a reason.** It was hard-coded to 8899 and parallel worktrees share a host:
a lane measured 8899 and got **another worktree's dev server**, so every figure it produced described
a different checkout. Both harnesses now read `SS_P3_PORT` (or `SS_SF_BASE`) and **print the base
they used**.

**Verify the document root before trusting any number.** With the wrong root every stylesheet returns
HTTP 200 as `text/html`, parses to **zero rules**, and a completely unstyled page reports "0 contrast
failures". `rules > 0` is the premise, not an observation.

**Measure with `APP_DEBUG` off.** With it on, a contrast harness measures `span.phpdebugbar-badge` at
3.89:1 and reports findings that are not in the product; the badge count varies by surface, so
subtracting a constant is wrong on the next one. Exclude `.phpdebugbar` **by ancestor** and state
which setting the run used.
