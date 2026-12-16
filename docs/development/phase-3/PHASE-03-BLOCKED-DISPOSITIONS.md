# Phase 03 — dispositions for every row that is not VERIFIED COMPLETE

**Prepared:** 2026-12-01 · **Branch:** `wk/store` · **Requirements discharged by this file:**
`P03-ACC-05`, and the dispositions half of `P03-M7-01`

**Matrix state, measured from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s Phase 03 section today:**

| | |
|---|---|
| rows in the Phase 03 section | **38** |
| VERIFIED COMPLETE | **23** |
| PARTIALLY IMPLEMENTED | **14** |
| IMPLEMENTED — VERIFICATION INCOMPLETE | **1** |
| **not VERIFIED COMPLETE, and therefore carried below** | **15** |

**20 → 21 ON 2026-12-01, AND THE ROW THAT MOVED IS THIS FILE'S OWN REQUIREMENT.** `P03-ACC-05`
asked for a dispositions document carrying every row in the matrix that is not VERIFIED COMPLETE,
each with a named disposition. That is what this file is, it is ratcheted in BOTH directions by
`Phase03DispositionsCoverEveryOpenRowTest`, and the row was therefore promoted by the lane that
built it rather than left for an integrator to notice. **The promotion costs this document a row
and every copy of three figures**, which is the ratchet working as designed: a row that closes must
LEAVE the dispositions table, because a disposition for a completed requirement is the stale
enumeration the row itself was raised about.

Those figures agree with the document's own per-phase summary row (`| 03 Storefront … | 38 | 23 |
**15** |`), which `MasterPlanTraceabilityCountsTest` ratchets.

**THE FOUR FIGURES IN THE TABLE ABOVE WERE STALE BY ONE UNTIL 2026-12-16, AND NOTHING CHECKED THEM —
WHICH IS THIS DOCUMENT'S OWN SUBJECT ARRIVING IN ITS OWN HEADER.** They read `21 / 16 / 17` against a
matrix that already held `22 / 15 / 16`: `P03-M7-01`'s promotion on 2026-12-01 moved *“nine ratcheted
figures in five documents”* and this table was not one of them, because
`Phase03DispositionsCoverEveryOpenRowTest` asserts the `all <n>` heading, the `n of m` summary and the
group sizes — not this block. The figures above are now the post-promotion ones (`P03-C-01`, below),
measured from the matrix's Phase 03 section in the same pass. **The lesson is the one CLAUDE.md §4
states in a line:** a duplicated figure is only safe if something checks it, and a table captioned
*“measured … today”* is the most convincing form an unchecked one can take. **Two of the 38 ids are not `P03-*`** —
`CUST-003` and `CUST-005` are decision-family ids filed in the Phase 03 section — and both are
carried here, because the question this file answers is "which rows are not complete", not "which
ids start with P03".

---

## 0. Why this file exists, and what it is not

`P03-ACC-05` is one sentence of the owner's: *"Anything blocked gets a disposition, not a silent
omission."* The matrix records that Phase 03 failed it:

> At least nine incomplete items left Phase 03 with no disposition of any kind — the precise failure
> mode the owner's rule exists to prevent. … Phase 2.5 produced a BLOCKED-DISPOSITIONS document;
> Phase 03 produced none.

This is that document, in the Phase 2.5 shape. It carries **all 15**, not the nine the matrix could
name.

**IT TOUCHES THE MATRIX FOR EXACTLY ONE ROW — ITS OWN — AND NOT FOR ANY OTHER.** Phase 2.5's
equivalent states the rule and it is the right one: *"A disposition is a decision about what to do;
it is not a claim that a capture now exists."* Promoting another row on the strength of this file
would be the falsification the owner's own directive forbids, and none is. Where work landed on this
branch, §2 says what the evidence is and **recommends** a promotion.

**THE ONE EXCEPTION IS NARROW AND IS ARGUED RATHER THAN ASSUMED.** `P03-ACC-05`'s requirement IS a
dispositions document; its `Next action` asked for this file by description. And the thing that
discharges it is not the file's existence but
`tests/Unit/Governance/Phase03DispositionsCoverEveryOpenRowTest`, which reads the matrix's Phase 03
section and this document's §7 table and asserts the SET in **both directions** — an open row with
no disposition reddens it, and so does a disposition for a row that has since closed. That is an
executable check over a coverage claim, which is a different kind of evidence from a capture that
nobody looked at. So that row was promoted on 2026-12-01 **by the lane that built the evidence**,
and §2 records what the promotion cost this document. Every other row's figures are still the
integrator's to reconcile, which is how the per-phase count stays trustworthy.

**The first version of this paragraph said the file must not touch the matrix at all.** It is
corrected rather than quietly widened, because the earlier sentence was the right default and the
exception needs the argument written beside it — otherwise the next lane reads "a document may
promote its own row" as a general licence, which it is not.

**EVERY DEFERRAL BELOW IS LABELLED WITH WHOSE IT IS.** `CLAUDE.md` §4.1 is explicit that "an
engineering report deferring something is not" an owner decision. Phase 03's existing deferrals
mostly fail that test — `P03-B-06`'s row says so in as many words: *"an ENGINEERING deferral with no
owner decision cited anywhere, so it is not OWNER-APPROVED DEFERRED."* So each row below carries
either **owner decision**, **recommended (not yet decided)**, or **engineering, landing now**.

---

## 1. The shape of the problem: 16 rows, five root causes

The 16 rows are not 16 problems.

| Group | Rows | What actually blocks it | Who can unblock it |
|---|---|---|---|
| **A** | 4 | nothing — engineering done or landing on this branch | an integrator, by merging and reconciling |
| **B** | 4 | content or judgement only a person can supply (legal text, contact details, native-Arabic review, human a11y review, visual acceptance) | **the owner** |
| **C** | 5 | a product decision with no engineering blocker: the front door, the content-management path, SEO's receiving phase, the reorder UI's fate, the review rule | **the owner** |

**`P03-C-02` MOVED FROM C TO A ON 2026-12-01** and the reason is worth keeping: it was filed as a
decision because the row's `Next action` reads *"decide and implement the front door"*. Measured,
the decision **could not be expressed in the product at all** — `display_landing` chose between the
vendored landing page and a login form, and neither is the official site. So there was engineering
underneath the decision, and it is done: the choice is a switch, the default is unchanged, and the
decision is still the owner's. The four `03-C` rows are separated properly in
`PHASE-03-C-FAMILY-DISPOSITIONS.md`, which also corrects the row's second option — *"the LandingPage
content links to it"* is an **operator content action** that works today, not engineering.
| **D** | 1 | a live defect, open and named | an engineer |
| **E** | 1 | a decision register that was never opened, which is the structural cause of several rows above | an integrator + the owner |

**Groups B and C are 10 of the 15.** The honest headline of Phase 03's coverage is therefore not
"eleven things are unbuilt" — it is **eleven things are waiting on a person, and Phase 03 never put
them in front of that person.** That is the real content of `P03-ACC-05`'s failure.

---

## 2. Group A — engineering done or landing on this branch (4 rows)

Disposition: **merge, then reconcile the matrix.** No owner decision is needed for the engineering;
`P03-A-02`'s visual acceptance is separate and sits in Group B.

### `P03-A-03` — product detail and checkout were never captured

| | |
|---|---|
| **Disposition** | **ENGINEERING, LANDING NOW.** Recommend promotion once the integrator has re-run the harness. |
| **What the row asked for** | *"Thread a per-store product slug through the harness, capture /product/{slug} and the checkout flow in the agreed combinations, and run axe and contrast over both."* |
| **What landed** | `StorefrontKeyboardMeasurementTest::SURFACES` now carries a path **and** a filename label, because `page.product` is `{storeSlug}/product/{product_slug}` and a `/` cannot go in a capture filename. Two surfaces added. Captures: **42** (7 surfaces × 3 themes × 2 locales), driven as **84 pages** (× 2 appearances), **2842 checks, 0 premise failures**. Both axe harnesses now reach the same two surfaces, with the product slug **discovered** per store from that store's own home page rather than hard-coded. |
| **What it found** | §2.1. Two finding categories that read **zero** across the five surfaces Phase 03 was measuring appear only here. |
| **What it found, axe** | §2.1b. **104 nodes across 3 critical/serious WCAG A/AA rules, and every one of them on the two surfaces that were never scanned.** |
| **What was then FIXED** | §2.1c. **104 axe nodes → 8, driven, same command same fixture.** `label` 48 → 0, `button-name` 32 → 0, `color-contrast` 24 → 8, and no untouched rule moved. |
| **What is still open** *(SUPERSEDED TWICE — read the two rows below before quoting this one)* | The axe sweep ran over **2 of 5 fixture stores**, for a fixture-reproducibility reason that is itself a finding (§2.2). Carried as a named residual, not as a pass. The remaining **8** nodes are stylique's own brand colour at 2.64:1, a pre-existing failure its stylesheet already declares and a visual-design decision rather than a defect fix. **Both halves of this cell are now false:** the *8* was corrected on 2026-12-01 (one component on all three themes, in two opposite appearance directions, 8 → 0 driven) and the *2 of 5* on 2026-12-02 (**one five-store run, 232 page loads, 0 nodes**, once the store set became reproducible). The cell is kept because it is what this row asserted at the moment the owner was asked `J52`. |
| **CORRECTED 2026-12-01 (LATER THE SAME DAY), AND THE CORRECTION IS THIS ROW'S OWN LESSON AT ONE MORE LEVEL** | **The row above was right that the sweep covered 2 of 5 stores and WRONG about what the remaining 8 were, for exactly that reason.** Run over the two stores rendering **techzonix** and **greentic**, `button.tab-button` fails again in the OPPOSITE appearance -- 3.14:1 and 3.07:1 on the dark card, **dark states only**, against stylique's 2.64:1 in light states only. So it was never *'stylique's own brand colour'*: it is **one component failing on all three themes, 24 nodes, in two opposite directions**, and the figure put to the owner as `J52` was half of it. **And the remedy was not a visual-design decision at all.** Every theme already declares `--brand-ink-on-surface` with both appearance arms, and stylique applies it **ten lines above the defect** to `.collection-sec ul li .tab-btn.active` -- the HOME page's collection tabs, on a route M2 scanned, versus the PRODUCT page's tab strip on a route nothing scanned. A repair that stopped at the edge of the measurement. Pointing the tab strip at that token changes no brand colour and no fill: driven, **8 -> 0**, 96 page loads. `J52` is corrected in place; `tests/Unit/Ui/StorefrontProductTabStripInkTest` (7 cases) and `tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py` (8 mutations, 7 caught, 1 declared survivor) pin it. **The fifth store was scanned too**: `p3fixt-no-theme`, 40 loads, 0 nodes, product detail not scanned because it has no catalogue and the harness says so. **AND THEN ALL FIVE WERE SCANNED IN ONE RUN, 2026-12-02: 232 loads, 0 nodes, with a negative control that reproduces stylique's 4 nodes at 2.64:1 when its repaired declaration is reverted -- which is also the first explanation anyone has had of the figure 8, since one stylique store yields 4 and the published run covered two.** |

#### 2.1 What the two missing surfaces were hiding

Fully attributed, by running each new surface in isolation and subtracting. The committed baseline is
`evidence/keyboard-appearance-2026-11-30/full-run-both-appearances.txt`.

| finding category | baseline, 5 surfaces (empty catalogue) | 5 surfaces, product seeded | 7 surfaces | **attributable to the 2 new surfaces** |
|---|---|---|---|---|
| no focus indicator at all | 0 | 0 | 48 | **48** |
| weak focus indicator (<3:1) | 83 | 102 | 144 | **42** |
| offscreen focus | 0 | 0 | 0 | 0 |
| **no accessible name** | 0 | 0 | 72 | **72** |
| tab-order inversion | 52 | 52 | 80 | **28** |
| click-only (not focusable) | 0 | 0 | 0 | 0 |
| tabbable but never reached | 4 | 4 | 16 | **12** |
| **total** | **139** | **158** | **360** | **202** |

The attribution is exact and additive: checkout alone measures 16 + 20 + 36 + 20 + 12 = **104**,
product detail alone 32 + 22 + 36 + 8 + 0 = **98**, and 104 + 98 = **202**.

**TWO CATEGORIES WERE ENTIRELY INVISIBLE.** `no-indicator` and `nameless` both read **0** over the
five surfaces Phase 03 measured, and **48** and **72** on the two it did not. So the gap was not
"two surfaces short of a full matrix" — the two uncaptured surfaces were the only ones carrying
these defect classes, and `PHASE-03-M2-PREMIUM-STOREFRONTS.md`'s *"0 nameless"* was a statement
about a subset that happened to exclude every form on the storefront. Checkout alone carries 36
unnamed controls per appearance, among them `input#register`, the bank-transfer receipt upload and
the order-note `textarea`.

**AND THE PUBLISHED BASELINE WAS MEASURED AGAINST A SHOP WITH NOTHING IN IT.** The measurement stores
had **no products**. Seeding one product per store — which `/product/{slug}` requires — adds **80
focus stops per appearance** and **19 weak-indicator findings** to the five original surfaces, with
`order-inversions`, `unreached` and both zero categories unchanged. The product appears on all five
(7× on home). So threading the slug through did not only add two surfaces; it made the existing five
representative for the first time. The 83 → 102 movement is a fixture correction, **not a
regression**, and no storefront paint file changed between the two runs (`git diff` over
`public/css/`, `themes/`, `resources/views/front_end/` since the baseline commit is empty).

**THE CAROUSEL ARTEFACT IS BOUNDED AT ±1, AND IT IS RUN-TO-RUN VARIANCE RATHER THAN A SWITCH.**
`order-inversions` reads **79 or 80** depending on the run: measured 79 on one unfrozen run, **80**
on the committed evidence run, and **80** with `SS_SF_FREEZE_CAROUSEL=1`. Every other category is
identical in all three. greentic's home carousel re-creates its slide DOM while the Tab walk is in
progress, so a stamped element can cease to exist between the enumeration and the press that would
have reached it — an instrument artefact that looks exactly like a keyboard defect. The table above
uses **80**, which is the figure the frozen run and the committed evidence run agree on, and at
which the attribution closes exactly: 52 + 28 = 80.

#### 2.1b axe — and every single violation is on the two surfaces nobody was scanning

`verify-a11y-matrix.cjs` over **96 page loads** (2 stores × 2 locales × 4 appearance states × 6
routes), `APP_DEBUG=false`, axe-core 4.10.2, tags `wcag2a/wcag2aa/wcag21a/wcag21aa`. 0 loads
rendered the wrong appearance or direction; every combination yielded a product route to scan.

| rule | impact | WCAG | rows | nodes |
|---|---|---|---|---|
| `label` | **critical** | 2.0 A — 4.1.2 | 32 | **48** |
| `button-name` | **critical** | 2.0 A — 4.1.2 | 16 | **32** |
| `color-contrast` | serious | 2.0 AA — 1.4.3 | 16 | **24** |

**BY ROUTE, from the harness's own per-route tally:**

```
button-name          /product/{slug}=32
color-contrast       /product/{slug}=24
label                /checkout=32  /product/{slug}=16
```

**`/product/{slug}` 72, `/checkout` 32, and the four routes Phase 03 was scanning — 0.** Not one
violation is on `/home`, `/product-list`, `/cart` or `/login`.

*(A first reading of this said "42 and 18". That was a count of printed detail LINES, which the
harness caps at 60, not a count of nodes — so it understated both. The tally above is the
instrument's own and is the figure to quote; the cap is why the per-route tally was added to the
harness rather than read off the detail list.)*

So `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §4.2's *"no axe-detectable WCAG 2.0 or 2.1 A/AA violation on
any of the 160 loads"* was **true of the four routes it scanned** and is not a statement about the
storefront. `P03-E-02`'s target **T7 (0 axe-detectable WCAG A/AA nodes)** is therefore **failing on
the storefront today**, which is why the targets document lists it as a ratchet rather than an
achievement.

The named defects, each measured in all four appearance states:

| what | where | why it matters |
|---|---|---|
| `button.quantity-decrement` and `button.quantity-increment` have **no accessible name** | product detail | The quantity stepper is icon-only. With the unlabelled `input.quantity` below, **the whole stepper is unusable to a screen reader** — it cannot be named, so it cannot be operated |
| `input.quantity` (text) has **no label** | product detail | — |
| `input#register` (checkbox, "create an account") has **no label** | checkout | A shopper using a screen reader cannot tell what they are agreeing to |
| `input[name=payment_receipt]` (file) has **no label** | checkout | The bank-transfer receipt upload. A payment path |
| `span.stock_status` "In Stock" at **3.29:1** | product detail, **light only** | `#16a34a` on `#ffffff`, against a 4.5:1 floor. **Dark reads 4.31:1 and passes** — so this is a light-mode defect, and a harness measuring one appearance would have missed it in exactly the direction `GAP-300` records |
| `button.tab-button` at **2.64:1** | product detail, **light only** | `#f8796c` on `#ffffff` |

#### 2.1c FIXED, 2026-12-01 — 104 nodes to 8, driven

The second slice. `axe-BEFORE-the-fixes-by-route.txt` and `axe-AFTER-the-fixes.txt` in the evidence
directory are the same command on the same fixture, before and after.

| rule | before | after | by route |
|---|---|---|---|
| `label` (critical) | 48 | **0** | `/checkout` 32 → 0, `/product/{slug}` 16 → 0 |
| `button-name` (critical) | 32 | **0** | `/product/{slug}` 32 → 0 |
| `color-contrast` (serious) | 24 | **8** | `/product/{slug}` 24 → 8 |
| **total** | **104** | **8** | |

**THE ARITHMETIC CLOSES AND THAT IS THE POINT.** The 24 `color-contrast` nodes were 16 `stock_status`
(2 stores × 2 locales × **4** appearance states) plus 8 `tab-button` (2 × 2 × the **2** light states).
16 were fixed, 8 remain, and **no rule that was not touched moved at all**.

**THE 8 THAT REMAIN ARE A PRE-EXISTING, ALREADY-DECLARED DESIGN DECISION, not a residue of this
slice.** Every one is `button.tab-button` at **2.64:1**, `#f8796c` on white — stylique's own
`--primary-color`. `themes/stylique/assets/css/main-style.css` records it in its own header:
*"Measured: #f8796c as text is 2.64:1 on white — a failure M2-B recorded and left open."* The same
colour at the same ratio is finding 1 of `StorefrontKeyboardMeasurementTest`'s declared remainder
(*"stylique's coral swiper arrow on white → 2.64:1"*), where its disposition is already *"needs a
visual-design decision"*. **Changing a theme's brand colour is not a defect fix and is not taken
here.**

**WHAT WAS FIXED, and why each control got the mechanism it did**

| control | fix | why not the other mechanism |
|---|---|---|
| the two stepper buttons | `aria-label` through the translator, icons marked `aria-hidden` | They have no text at all, so there is nothing to associate; an invisible name is the only name available |
| the quantity input | the visible `quantity:` text became a real `<label for>` instead of an `<h3>` | The visible text **was already there and already translated**. Associating it helps a pointer user too — clicking the label now focuses the field — where an `aria-label` would have helped only a screen reader |
| checkout's *"Create an account?"* | `for` corrected to the control's real id | **There was never a missing label.** It pointed at `create-account`, an id that exists nowhere in the repository, while the sibling view `front_end/common/checkout/checkout_form.blade.php` already wrote the correct form against the same control. One of two copies had drifted |
| the bank-transfer receipt upload | a new visible translated `<label for>` | It had no label, no id and no placeholder. A file input announces its own button text and nothing about what to choose, so a visible label is what a sighted shopper needed as well |
| `stock_status` in stock | light `green-700` in the view, dark `#4ade80` in `storefront-appearance.css` | **A single utility cannot satisfy both appearances** — `green-700` is 5.02:1 on white but **2.84:1** on `rgb(38,43,51)`. And the dark value cannot go in the theme stylesheet: the Tailwind runtime JIT injects utilities *after* it, so at equal specificity the utility wins. The appearance layer's `!important` attribute-scoped arms are the only place that paints |
| `stock_status` out of stock | dark `#f87171` in the appearance layer | **Nothing measured this and it was fixed anyway.** `text-red-600` is 4.83:1 on white (a pass, left alone) but **2.95:1** in dark. axe never saw it because the fixture product was in stock, so that branch never rendered. Fixing the measured twin and leaving its sibling is the failure this project names worst |

**THE CONTRAST FIX IS SCOPED TO THE COMPONENT, DELIBERATELY.** `text-green-600` appears 10 times and
`text-red-500` 51 times across the storefront views. A blanket override of those utilities in the
appearance layer would repaint elements nothing in this slice measured, which is the shape of change
whose effects cannot be accounted for. **The systemic question — whether the storefront's semantic
colour utilities should be appearance-aware as a family — is recorded here for the owner and not
answered by a wide `!important`.**

#### 2.1d A CORRECTION TO THIS DOCUMENT'S OWN EARLIER READING, AND TO THE CENSUS THAT FOUND IT

Two figures in the first version of §2.1b were wrong, both in the direction that flatters the
report, and both are corrected above:

1. **`"In Stock"` was recorded as failing in LIGHT ONLY, at *"3.29:1 light (4.31:1 dark, so
   light-only)"*. It fails in all four appearance states.** 4.31:1 is below the 4.5:1 floor for
   normal text, and the dark rows are in the same axe output — they were read as a pass because
   4.31 looked comfortable. A threshold is a threshold; 4.31 < 4.5.
2. **A source census of broken `<label for>` associations reported 15; the real figure is 11.** It
   read only the HTML attribute spelling `id="x"` and missed `'id' => 'x'` inside a `Form::`
   options array, so four correctly-associated checkout fields were reported as broken. **The
   browser is what caught it:** axe reported 2 `label` violations on checkout where the census
   claimed 5, and axe reads the rendered DOM. When a source census and a real browser disagree
   about the same page, the browser is describing the product. Both spellings are enumerated now,
   and the test's own docblock carries the lesson.

The 11 real ones were 4 on the NMI card-payment form, 6 on the storefront registration form and 1
on checkout — **all fixed**, each by giving the input the id its existing label already named, so no
label text changed and no translation was needed. Note that **axe could not have found most of
them**: its `label` rule asks whether a control has *any* accessible name, and a `placeholder`
counts as a weak one — so an input whose label points at nothing but which carries a placeholder is
not an axe violation, while the label still focuses no field when clicked.

**PINNED SO IT CANNOT COME BACK.** `tests/Unit/Ui/StorefrontAccessibleNamesTest` gained the two
stepper buttons in its existing icon-only census, a new census asserting every static
`<label for>` resolves to an id in the same view (75 targets checked, 18 skipped as dynamic and
**counted**), and a provider for the two fields that had no name at all — which also asserts their
labels go through the translator, because a label hard-coded in English is the greentic
`aria-label="Account"` defect in another syntax.

#### 2.2 Two residuals this row keeps, named rather than absorbed

1. **The axe sweep covered 2 of 5 fixture stores. BOTH HALVES ARE NOW FIXED AND THE FIVE-STORE
   RUN HAS HAPPENED (2026-12-02); THE DATED CAPTURE SET STILL STANDS AS DATED.**

   **CLOSED 2026-12-02.** 232 page loads in ONE run over all five stores, 0 axe nodes, 0 appearance
   or direction mismatches, no `SS_P3_STORES` banner. The store-set half was **one environment
   variable**: with no `.env` `APP_ENV` defaults to `production`, `seed-p2dev.php:15` refuses outside
   local/testing and is the only creator of `damascus-textiles` and `aleppo-soap`, and
   `tinker --execute` prints that exception and **exits 0** -- so three commands reported success for
   a fixture missing 40% of itself. `seed-storefront-fixture.php` now refuses an incomplete set and
   names the cause. `evidence/p03-fixture-store-set-2026-12-01/`,
   `evidence/p03-a03-five-store-axe-2026-12-02/`. **The paragraphs below are kept as the record of
   what the gap WAS**, including the media half fixed a day earlier. `seed-storefront-fixture.php` used to refuse a store whose images
   were not already at `uploads/<store_id>/p3fixt`, against a committed tree keyed **2, 5 and 6** —
   the ids an *earlier* run happened to assign. Driven on a clean database: `migrate` + `db:seed`
   issues **1 `my-store`** and **2 `stylique`**, the fixture creates **3, 4, 5**, the seeder refused
   at *"store `p3fixt-homs-tech` (id 4) needs its images at `uploads/4/p3fixt`"*, and **`aleppo-soap`
   does not exist on a clean database at all** — so one of the two stores this sweep covered is a
   `seed-p2dev.php` artefact.

   The committed source is now keyed by **slug** and staged at `uploads/<resolved id>/`, which leaves
   the **stored** path id-keyed exactly as `StoredPathPolicy` (P1-SEC-28) requires and adds nothing
   to the tracked `uploads/` tree, so owner Decision 11 is untouched. `.gitignore` moved from three
   ids to `/uploads/*/p3fixt/`, because seeding a clean environment had left `?? uploads/4/`
   untracked and **unignored**. Driven after: 26 tiles copied, 0 refusals, both theme stores seeded.
   Pinned by `StorefrontFixtureMediaIsNotServedTest` (6 cases) and
   `tests/Support/bin/mutate-p03-a03-fixture-slug-keying.py` — 6 mutations, 6 caught.

   **THE STATED REASON FOR THIS PARAGRAPH IS GONE, AND THE CONCLUSION STANDS ON A DIFFERENT ONE.**
   It read: *"The captures in `evidence/p03-a03-product-checkout-2026-12-01/` are NOT reproducible
   store-for-store, and deliberately not regenerated: they name `damascus-textiles` and
   `aleppo-soap`, and a reader reproducing the run now gets the `p3fixt-*` stores."* **A reader
   reproducing the run now gets `damascus-textiles` and `aleppo-soap` as well** — the store set
   became reproducible on 2026-12-01, so those captures **are** reproducible store-for-store.

   They are still deliberately not regenerated, for the reason that was always the real one:
   **rewriting which stores a dated measurement was about would be inventing a measurement**, and
   that holds whether or not the stores can be recreated. The difference matters because the old
   wording made the decision look forced; it was a choice, and it is the same choice now.
   `SS_P3_STORES` narrows a run and **prints that it did**, so a narrowed figure still cannot be
   mistaken for the five-store matrix — and the five-store matrix now exists
   (`evidence/p03-a03-five-store-axe-2026-12-02/`).
2. **Checkout's order summary is not in any capture, and cannot be.**
   `public/assets/js/front-theme.js` replaces `.checkout_page_cart` wholesale from an AJAX response,
   and the server-rendered panel is **0 bytes of inner HTML** — measured. So the capture covers the
   checkout **form** (20 inputs, 13 buttons, 1 select, 1 textarea) and **not** the order summary. A
   cart line would not change the static capture. Named here because an instrument's blind spot that
   nobody writes down becomes a clean bill of health.

### `P03-A-04` — keyboard operation

| | |
|---|---|
| **Disposition** | **ENGINEERING COMPLETE; the row's own `Gap` field is stale.** Recommend the integrator correct the field and promote. |
| **Why** | The row is **internally inconsistent**: its `Actual behaviour` says *"KEYBOARD OPERATION IS NOW MEASURED (corrected 2026-11-30 — this clause was stale) over 60 pages"*, while its `Gap` field still says *"has no evidence of any kind on the storefront."* Both cannot be true. The measurement exists and this branch extends it from 60 to **84 pages**. |
| **Residual** | The human a11y review is a separate owner item (Group B, `P03-D-07`) and is not the discharge of this requirement — which is what the row's `Next action` already says. |
| **2026-12-01 — THE DEFECT SET IS NOW ONE OPEN OWNER DECISION AND NOTHING ELSE** | Re-measured over the same 84 pages with four instrument corrections, each with a negative AND a positive control: no-indicator **0**, weak-indicator **104**, offscreen **0**, nameless **0**, order-inversions **0**, click-only **0**, tabbable-never-reached **0**. The negative control reproduces the published baseline exactly (48 / 144 / 80) with every correction switched back off, and **no file under `public/css/`, `themes/` or `resources/views/front_end/` changed** — so the figures moved because the instrument did. The 104 are wholly `J15` / `GAP-300`, whose own figures were corrected in its entry because the owner was being asked to choose a remedy against partly-artefact numbers. `docs/development/phase-3/evidence/p03-a04-instrument-truth-2026-12-01/`. |
| **Still NOT promotable, and the reason is unchanged** | INP is a field metric deferred to Phase 05 as an **engineering recommendation**, not an owner decision (`P03-E-02`), and the human accessibility review is `P03-D-07`'s. Neither is discharged by a better measurement. |

### `P03-E-02` — performance targets

| | |
|---|---|
| **Disposition** | **ENGINEERING, LANDING NOW**, with one limb **RECOMMENDED (not yet decided)**. |
| **What landed** | `PHASE-03-PERFORMANCE-TARGETS.md` — nine targets (T1–T9) covering LCP, CLS, accessibility, focus-indicator contrast and rendering correctness, each set against the figure that was actually measured and each carrying M2's caveats verbatim. |
| **INP** | **Deferred to Phase 05 (Marketing & Analytics)**, because INP is a field metric and field instrumentation is that phase's scope. **This deferral is a recommendation, not an owner decision**, and the targets document says so. `P03-E-02` is not dischargeable as complete until the owner rules on it. |
| **AND IT IS NOW IN FRONT OF THE OWNER, 2026-12-01** | **Raised as `J160`.** The row above states the problem and then leaves it where this document's own §3 says Phase 03 kept leaving things: *'eleven things are waiting on a person, and Phase 03 never put them in front of that person.'* A deferral written into an engineering document, with the requirement then held open because an owner decision is missing, **is that failure committed inside the file describing it**. `J160` puts it with four options and no recommendation dressed as a decision. |
| **AND THE TARGETS DOCUMENT HAD GONE STALE INSIDE ITSELF** | §2's T7 row said *'those 104 were fixed and the figure is now 8'* while §3, seventy lines down, said of the same six defects *'None is fixed.'* Two copies of one figure in one file, disagreeing, with nothing asserting either -- `CLAUDE.md` §4's hazard inside the one Phase 03 document written to stop figures drifting. Corrected, and a new §2.1 derives every current-state figure from the transcript it is read from. `tests/Unit/Governance/Phase03PerformanceTargetsTest` (5 cases) asserts the derivation in both directions, plus that this requirement's row names the document -- it read *'NO PROJECT TARGETS WERE EVER SET'* for as long as the document existed beside it. `tests/Support/bin/mutate-p03-e02-targets-ratchet.py`: **10 mutations, 9 caught, 1 declared survivor**. |
| **Written down failing** | **T8 (focus-indicator contrast ≥ 3:1) is violated 104 times, corrected 2026-12-01 from 144** — the earlier figure was a same-tick read of an animated `outline-color` and the negative control reproduces it; see `P03-A-04` above. It is recorded as a target the project is failing, not omitted. T2 is deliberately set *above* a measured outlier (1456 ms on stylique) and says so. |

### `P03-ACC-05` — honesty / dispositions · **PROMOTED 2026-12-01, so it is no longer carried below**

| | |
|---|---|
| **Disposition** | **DISCHARGED BY THIS FILE, AND THE MATRIX ROW WAS MOVED TO `VERIFIED COMPLETE` BY THE LANE THAT BUILT IT.** |
| **Why it was promoted here and not left to an integrator** | The first version of this file said *"IT DOES NOT TOUCH THE MATRIX, AND THAT IS DELIBERATE"*, on the ground that promoting a row on the strength of a document would be a falsification. That ground holds for the OTHER rows and does not hold for this one: `P03-ACC-05`'s requirement IS a document, its `Next action` was *"Produce a Phase 03 dispositions document carrying every row in this matrix that is not VERIFIED COMPLETE, each with a named disposition"*, and the document's coverage is asserted in **both directions** by `Phase03DispositionsCoverEveryOpenRowTest` — an open row with no disposition reddens it, and so does a disposition for a row that has since closed. So the evidence is an executable check rather than the existence of a file. |
| **Residual** | None. All 15 rows are carried, which is 6 more than the matrix could name. (16 and 7 until 2026-12-16, when `P03-C-01` was promoted on `D-21` and left the §7 table.) |
| **What the promotion cost, recorded because it is the ratchet's point** | This row left the §7 table, group A went 6 → 5, the row-count phrase in three headings went from eighteen to seventeen, the header figures went 20/17/18 → 21/16/17, and the owner summary's four-way split went 11+5+1+1 → 11+4+1+1. Every one of those is asserted. **A promotion that did not move them would have been caught, which is why it was safe to make.** The count phrase is spelled out in words here on purpose: `test_every_copy_of_the_row_count_is_the_real_one` matches `all <n>` **anywhere in the document**, so writing the old figure in that form — even while explaining that it changed — would redden the ratchet. That is CLAUDE.md's census-satisfied-by-prose trap, met inside the edit that moved the figure. |

### `P03-M7-01` — the closeout package · **PROMOTED 2026-12-01, so it is no longer carried below**

| | |
|---|---|
| **Disposition** | **VERIFIED COMPLETE (2026-12-01).** All four artefacts its own `Next action` names now exist, and **not one of them is a document that can go stale quietly** — which is the only reason this row is promotable rather than merely written. |
| **The four, and what stops each going stale** | (a) **coverage matrix** — `PHASE-03-COVERAGE-MATRIX.md`, **generated** by `tools/build-coverage-matrix.py` with a `--check` mode asserted in both directions by `Phase03CoverageMatrixIsGeneratedTest`, and its inventory is **derived from the filenames** rather than hand-maintained as Phase 2.5's is. **THE TOTALS ARE DELIBERATELY NOT REPEATED HERE ANY MORE — read §1 of that generated document.** This sentence carried *"1,084 captures, 10 declared directories"* until 2026-12-16, against a measured **1,200 and 12**: a second, unasserted copy of a figure whose first copy is generated and ratcheted, so the generator stayed honest while the prose about the generator rotted by 116 captures and two directories. Re-measured with the generator's own check mode (`python3 -I docs/development/phase-3/tools/build-coverage-matrix.py --check` -> *"up to date: 1200 capture(s), 0 unparsed, 0 undeclared directory/ies"*, exit 0). Deleting the copy rather than updating it is this project's own rule, recorded for `/tenant-check`'s outcome counts and applied here to the paragraph whose whole subject is what stops a figure going stale. (b) **dispositions** — this file, asserted in three directions. (c) **decision register** — `PHASE-03-DECISION-PROVENANCE.md`. (d) **owner-facing acceptance report** — `PHASE-03-ACCEPTANCE-REPORT-AR.md`, in Arabic as Phase 02's is, every figure derived from the traceability matrix's Phase 03 section and asserted by `Phase03AcceptanceReportFiguresTest` (**5 mutations, 5 caught**). |
| **Why the order was forced, not chosen** | This row's earlier disposition said (c) *"cannot be written before (a) and (b)"*. That was right, and it is why the row closed over four changes rather than one. |
| **What is NOT discharged** | **Owner visual acceptance**, which is a separate STATE and is `P03-A-02`'s — Group B. The row is promoted in exactly `P03-B-02`'s shape (engineering plus evidence, acceptance left open and named), and that citation is declared with its reason in `RowsDoNotNameCompletedRequirementsTest::LEGITIMATE`, because promoting a row makes every undeclared mention of the row it cites fire at once. |
| **What the promotion cost, recorded because it is the reusable part** | **Nine ratcheted figures across five documents** moved with it — the matrix's summary table (two statuses), its narrative headline, its published-five-figure block (two statuses), its per-phase table, `CLAUDE.md` §4 and §5, `PROJECT-STATE.md` (three places), this file (four places) and the acceptance report itself. **The ratchets named all nine on the first red run.** Without them a promotion moves one row and leaves the duplicated figures for a reader to find later, which is the staleness this project keeps paying for. |


---

## 3. Group B — waiting on the owner for content or judgement (4 rows)

Disposition for all four: **OWNER ITEM, OPEN. No engineering action is available.** Phase 03's
failure on these was not that the work was not done — it is that **they were never put in front of
the owner**, which is why they appear in no outstanding list.

| row | what the owner must supply | what engineering has already done | what must not happen |
|---|---|---|---|
| `P03-C-03` | **Published contact details** and **approved legal text** for five documents | The pages ship as honest placeholders | **No legal or contact copy may be written by engineering.** The owner's own restrictions reserve legal and commercial policy, and inventing either would be worse than the empty page |
| `P03-D-03` | A **native Arabic typography review** | Code-sample rendering is closed by `GAP-106` — `products/import-from-a-file` carries a fenced CSV block in both locales and `DocumentationRenderer::isolateCode()` isolates every code run's direction | Declaring Arabic typography acceptable on the strength of a contrast harness |
| `P03-D-07` | A **human accessibility review** | Automated coverage: axe over the matrix, plus the keyboard/focus measurement in §2.1 | Reading "0 axe violations" as an accessibility pass. axe automates roughly a third of WCAG — M2 and the harness both say so in their own output |
| `P03-A-02` | **Visual acceptance** of the Phase 03 captures, in the Phase 2.5 shape (where 24 surfaces were accepted after thirteen corrections) | Captures exist for the storefront (160 loads), the platform site and docs (44 loads), the theme editor (20 cells) and now product detail and checkout | Calling "premium" accepted. No human has accepted any Phase 03 surface |

`P03-A-02` carries a second, separable limb: **whether the browser harnesses become CI gates or are
declared manual-by-design.** `grep` of `.github/workflows/ci.yml` finds no reference to
`storefront-matrix.cjs` or `platform-site-*.cjs`, so today they are manual and undeclared.
**Recommendation (engineering, not decided):** declare them **manual-by-design**. They need a dev
server, a seeded fixture and a browser. A CI gate on that foundation would be red for environmental
reasons and would be switched off within a week.

> **ONE OF THE THREE STATED GROUNDS WAS REMOVED ON 2026-12-02 AND THE RECOMMENDATION IS NOT
> RESTATED ON IT.** This paragraph read *"a dev server, a seeded fixture, a browser and — as §2.2
> shows — an `uploads/` state that is not reproducible from a clean database"*. That fourth ground
> no longer holds: the fixture's media keying was fixed on 2026-12-01 and its **store set** the same
> day, so `migrate:fresh --seed` + `seed-p2dev.php` + the phase-3 fixture now produces all five
> declared stores with 0 refusals, and the tool **refuses** an incomplete set rather than reporting
> success (§2.2, `evidence/p03-fixture-store-set-2026-12-01/`). The recommendation **still stands on
> the remaining three grounds**, which are unchanged and are real costs. It is recorded this way
> rather than silently re-worded because the owner is being asked to rule on this (`J78`) and an
> argument resting on a refuted premise is exactly what a decision package must not carry.

---

## 4. Group C — product decisions with no engineering blocker (5 rows)

Disposition for all five: **AWAITING AN OWNER DECISION.** Each is a question, not a backlog item,
and engineering has a recommendation for every one. **None of these is decided by this file.**

| row | the question | engineering's recommendation | the cost of not deciding |
|---|---|---|---|
| ~~`P03-C-01`~~ **ANSWERED `D-21`, 2026-12-06; ROW PROMOTED 2026-12-16** | ~~Accept the architectural deviation — first-party code-owned pages instead of `LandingPage` content?~~ | ~~**Accept**, on M5 §2's measurements~~ **ACCEPTED** — *“Approved as built”*, under the December brief's grant of decision authority over architecture, with the measurement attached: the prohibition's target (a second landing-page **engine**) is absent. Recorded in `AUTONOMOUS-DECISIONS-2026-12-06.md` `D-21` and `PHASE-03-C-FAMILY-DISPOSITIONS.md` §5A Q1, and ratcheted in both directions by `Phase03OfficialSiteDecisionsStayRecordedTest` | The cost named here is DISCHARGED: a register for the approval to live in was opened on 2026-12-01 (Group E) and the approval lives in it. The row left this document's §7 table on 2026-12-16 — **a disposition for a completed requirement is the stale enumeration `P03-ACC-05` was raised about**, so the row count and the group size moved with it |
| `P03-C-02` | What is the **front door**? Either `/platform` becomes what `/` serves, or `LandingPage` links to it | Decide either way; both are small | **Seven well-built, well-tested pages that no visitor path reaches.** Recorded in neither M5 §11 nor the final report |
| `P03-C-05` | Accept code-owned marketing copy, or schedule a managed-content path? | Record the acceptance **and** name where legal text is published from | Knock-on: the five legal documents and the contact details the owner must supply **can only be published by a developer** |
| `P03-MP-01` | Which phase receives the remaining SEO limbs — **`hreflang` for ar/en** and **`robots.txt`**? | **RAISED 2026-12-01 as `J112` (hreflang) and `J113` (robots.txt)** — and the question turned out NOT to be "which phase": neither limb is buildable as specified. `hreflang` needs a per-language URL and the storefront's language is a cookie, so every alternate would point at the page itself; `robots.txt` sits at the shared host root, and a per-store `{slug}/robots.txt` is a route no crawler requests. Each entry states the measurement and the options, with no recommendation. **ANSWERED AND BUILT 2026-12-02 — and the claim in this cell that *"neither limb is buildable as specified"* was true of the code and wrong as a conclusion.** The owner refused both closes and named the constraint (*"preserve existing shared URLs and use a backward-compatible URL strategy"*), which selects the additive locale parameter and the sitemap INDEX. Both limbs ship | **ALL FIVE SEO OBLIGATIONS NOW LANDED.** hreflang for ar/en on the storefront and the official site, with a locale-carrying canonical so the variant is not collapsed; `robots.txt` as a middleware-free, zero-query route carrying a `Sitemap:` line; a `<sitemapindex>` over every active store plus the official site; and `xhtml:link` alternates in every per-store entry with its `<loc>` values unchanged. Nothing is awaiting a receiving phase. Residuals are named in `PHASE-03-MP-01-MULTILINGUAL-SEO.md` §8 |
| `P03-B-06` | Decision **`I18`**: make the three `main_file.blade.php` consume saved ordering, or **withdraw the reorder screen**? | ~~Decide; do not leave it shipping~~ **ANSWERED AND BUILT 2026-12-06** | **Re-verified on this branch after the merge (§6): the engineering option ships.** `StorefrontSectionOrder` is present and all three `main_file.blade.php` carry the `@push`/`@stack` sequence (10/11/12 pushes, 1 stack each). The final report's *"deferred; waits on the storefront consuming saved ordering (Phase 04)"* is an **engineering** deferral with no owner decision, and the thing it waits on is already built. **AND `I18`'s REMAINING HALF — the themes' declared tokens — CLOSED 2026-12-06, BECAUSE IT WAS NOT A PRODUCT QUESTION:** nobody has to decide which sections a theme renders, since the theme's own `main_file.blade.php` already says, so the mismatch was a defect in the theme data; greentic gains the control, which was never a position anybody took but what an absent `is_order` flag did. The withdrawal option is **declined on the record** — withdrawing a control that now works end to end in three themes and both locales would reduce approved scope. See the `P03-B-06` section of `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` for the evidence and the two further defects this uncovered (an untranslated noun inside every translated phrase on the screen, and a WCAG 2.5.3 title/name disagreement found by the mutation roster). **Row still open on human acceptance — linguistic and visual — which engineering may not claim** |
| `CUST-005` | Decision **`J19`** — the review rule itself | Answer `J19` | The *verified-purchase* clause is a business rule, not engineering. **AMENDED 2026-12-05 — THE SECOND SENTENCE OF THIS CELL IS CLOSED AND IS KEPT ONLY AS THE RECORD OF WHAT IT NAMED.** It read: *“the record is point-in-time with no reversal, so a later cancellation does not withdraw the badge — named, not assumed safe”*. `App\Support\Commerce\VerifiedPurchaseReversal`, a limb on `OrderObserver` for cancellation and whole-order return, a limb on `OrderRefundObserver` for a settled refund, and clause 3b of `VerifiedPurchase` (so creation and withdrawal ask one question) now withdraw it, re-assessing rather than writing a zero so a second qualifying order keeps a badge the shopper earned; `VerifiedPurchaseWithdrawalTest` holds it, 13 cases, and a 17-mutation roster is 15 caught with 2 declared equivalent (one of which found a real hole in the suite and is the reason a thirteenth case exists). **AMENDED 2026-12-06 — `J19` IS ANSWERED AND THE GATE IS BUILT, AND THE SENTENCE BELOW IS KEPT AS THE RECORD OF WHAT IT NAMED.** It read: *“WHAT STILL BLOCKS THE ROW IS ONLY `J19`, which is unchanged: whether a review *requires* a purchase, and what becomes of the reviews already published without one, is a product rule and `Gap193ReviewPurchaseGateAndTenancyTest` pins the gate's absence on purpose”*. Answered under the standing instruction not to leave an approved requirement permanently unbuilt: it is a **per-store merchant setting, `review_requires_purchase`, OFF by default**, and **reviews already published stay published** — a single platform-wide answer is wrong in both directions, and a merchant knows which kind of shop they run where the platform does not. `App\Support\Commerce\ReviewEligibility` carries the argument; both storefront doors consult it; the merchant's surface is a Review Settings tab on the existing Settings screen. **The pinned absence is NOT weakened** — its fixture writes no setting row, so it describes a store with the gate off and stays green and still true; the inverted case it asked for is a new file, `ReviewPurchaseGateTest` (32 cases, 24 of 25 mutations caught). **WHAT STILL BLOCKS THE ROW:** `Wishlist`'s own store predicate is unmeasured (the framework does not scope it), and **human acceptance — including linguistic acceptance of the Arabic strings — is outstanding and is not engineering's to claim** |
| `P03-D-04` | Decision **`I19`** — who owns documentation (the names) | Name a documentation owner | The process is written (`PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §3) and `DocumentationStatus` plus a CI-gated status census and an operator editorial screen exist. **Only the names are missing** — **and that was ALREADY true when this cell was written, while the traceability row and the process document both still carried the seeded-permission clause as outstanding work. Corrected 2026-12-06:** `Review Documentation` is seeded, `documentation_reviewers` has a migration, the delegate form is on the operator's screen and `DocumentationEditorialAccess` admits a delegate (41 passed / 200 assertions). This table's cell was the accurate one; §3.2 step 3 of the process document was telling a delegated reviewer the screen was *"platform operator only"*. Both names stay unnamed by the owner's standing ruling (*"Do not invent named personnel"*), now ratcheted in both directions by `DocumentationEditorialRolesStayUnnamedTest` |

---

## 5. Groups D and E — an open defect, and the register that explains several rows

### Group D — `CUST-003`: `GAP-356` CLOSED at three call sites, the general question OPEN as `J36`

**THIS ENTRY CARRIES TWO FACTS AND USED TO CARRY ONE.** It was headed *"a live defect, OPEN"* and
gave `GAP-356` as its whole substance, while `MASTER-PLAN-GAP-REGISTER.md` and the traceability
matrix both recorded that same id **CLOSED**. Each document was defensible on its own and together
they were a flat contradiction, so a reader had to pick — and the one they would pick is the one
that sends a lane to redo a finished fix. The matrix's `Next action` says so in capitals: *"do not
redo it."* Both halves are now stated here, and
`Phase03DispositionsCoverEveryOpenRowTest::test_group_d_states_both_the_closed_call_sites_and_the_open_decision`
fails if either is deleted — including the "tidy" that would delete the open half and declare the
row done.

| | |
|---|---|
| **Disposition** | **ROW STILL OPEN, AND THE DEFECT INSIDE IT IS CLOSED.** The two are not the same object. `CUST-003` is not `VERIFIED COMPLETE` because its remaining substance is owner decision `J36` plus `GAP-190`'s Arabic synonym work (`J38`). **AMENDED 2026-12-06 — `J38`'s *dynamic filters* half is ANSWERED IN ENGINEERING and built**, which narrows the row without closing it: the storefront now derives its facets from the attributes the merchant has put on published products in that store (`App\Support\Storefront\ProductFacets`), with live counts, a two-distinct-term floor, and the in-stock, rating and price-band filters wired to the web panel and restored from the query string. The decision in one sentence: *a filter is dynamic when the catalogue decides it exists* — which is why `J38`'s “two different projects” collapse into one once the attributes are the merchant's own. `StorefrontDynamicFacetsTest` (27 cases) and `StorefrontFacetPanelAppearanceTest` (8) hold it; 24 of 24 mutations caught. What is left of `J38` is the curated synonym dictionary «مرادفات» and the Persian/Urdu letter ruling. The *engineering* defect that used to be this entry's substance is finished. **Not dispositioned away, and not discharged here either:** only `J36` can close the row. |
| **`GAP-356` — CLOSED, and re-verified** | **CLOSED 2026-11-30 at the three storefront call sites, re-verified by execution 2026-12-01, and re-read on this branch after the merge (below).** `Category::product_details()` is `hasMany(Product::class, 'category_id', 'id')` with **no `status` filter**, and stylique's and greentic's home-page category blocks iterate it — so the home page listed unpublished products with a price and an add-to-cart control. The predicate is now at the **three storefront call sites**: `HomeController::storeSlug()`'s `$top_categories` and **both** branches of `getProductCategory()`. A **store** predicate landed with it, for a second measured defect rather than as a precaution: `Product` is outside `config/tenancy.php`'s `scoped_models`, the relation keys on `category_id` alone and `products.category_id` carries no foreign key, so a store-B product moved on to a store-A category id **was listed on store A's home page**. Evidence: `tests/Feature/Storefront/CategoryListingsDoNotOfferUnpublishedProductsTest` — 6 tests, 5 red before the fix; `tests/Support/bin/mutate-gap356-category-listing.py` — 5 mutations, 5 caught. |
| **Why the relation is still unfiltered** | On purpose, and a test holds it. `Category::getTotalProductAttribute()` counts the same relation for a **merchant**, whose "how many products are in this category" must keep counting the ones they have unpublished. The fifth mutation in the battery is the predicate moved **on to** the relation, which is the shape this row rejects. |
| **What is OPEN, and whose it is** | **Decision `J36`, the owner's.** A comment-stripped, brace-matched-per-method census found **26** further storefront methods reading `products` with no `status` predicate, and **several must not have one** — an order already placed must still resolve its product after the merchant unpublishes it, so a blanket predicate would break fulfilment. Carried meanwhile by a **bounded** assertion (`<= 24`), so closing a door cannot redden it and only opening a new one can. **Answer `J36` before touching the other 26 sites.** `GAP-190`'s synonym half and the filter question are `J38`'s and are sized, not built. |
| **Note** | The same shape as the defect `P03-MP-01` found on this branch — `product_detail()` resolving without a `status` predicate, so an unpublished product kept a publicly reachable, `index, follow` page while the sitemap withheld it. **Both are now fixed**; the sentence that said *"one was fixed; this one is open"* was true of the general question and false of this defect, which is exactly the conflation this entry now refuses. |

**Re-read on `wk/store` after merging `origin/claude/zealous-faraday-lsli57`**, so the closure is
not being taken from another document:

```
app/Http/Controllers/HomeController.php   $top_categories  -> where('status', 1)->where('store_id', $store->id)
app/Helper/helper.php    getProductCategory()  $published   -> where('status', 1)->where('store_id', $storeId)
                                       both branches use $published  (whereIn + bare)
app/Models/Category.php  product_details()  -> hasMany(Product::class, 'category_id', 'id')   [deliberately bare]
```

### Group E — `P03-M0-01`: the decision register, opened 2026-12-01

| | |
|---|---|
| **Disposition** | **OPENED 2026-12-01** as [`PHASE-03-DECISION-PROVENANCE.md`](PHASE-03-DECISION-PROVENANCE.md) — and deliberately NOT as a decision register. All three M0 decisions are recorded with their actual basis; **one of three has any owner trace, and it is about the storage shape rather than the question.** What remains is an owner **ratification**, so this row is the owner's rather than phase 03's. |
| **Why it matters beyond its own row** | It is the **structural cause** of `P03-C-01`, `P03-C-05` and `P03-B-06` reading as undocumented: M0's done-when required decisions recorded, and two of three have only an engineering rationale inside a milestone document. There is no register for an owner ruling to live in, so engineering calls and owner decisions are indistinguishable in the record — which is precisely how `P03-B-06` came to carry an engineering deferral that reads like an approved one. |
| **Ratcheted 2026-12-01** | `tests/Unit/Governance/Phase03DecisionProvenanceTest` (4 cases) asserts all three are recorded, that **no decision claims an owner ruling that has not happened**, that **no `D-` id is minted beside a decision**, and that the row names the record and `J75`. The guarded failure is **forgery rather than staleness** and it is one line long: writing `DECIDED` into an owner-ruling cell, or an id into the product's sequence, makes an engineering document the authority for three choices nobody with standing took, and closes the row on nothing. `tests/Support/bin/mutate-p03-m0-01-provenance-ratchet.py`: **7 mutations, 6 caught, 1 declared survivor**. The row's `Responsible` is corrected to *owner (ratify all three); phase 03 only if one is overruled*, which `J75` said was owed whichever way the owner answers. |
| **What it contains** | All three M0 decisions with their **actual basis**, each flagged *owner-ruled* or *engineering call nobody has ruled on*, plus what an overrule would cost — because §M0 warned that taking decision 1 late *"invalidates every capture made before it"*, and roughly half of Phase 03's rendered evidence is four-combination. **Decision 3 chose OUTSIDE the three options the question listed**, on a measured Arabic-orthography argument, which is a slightly larger ask than ratifying a menu choice. No `D-` id is minted: the register runs to `D-42`, `D-43` is reserved and unwritten, and an id in that sequence means an owner decided. |

---

## 6. `P03-B-06` re-verified after the merge, and deliberately left alone

The instruction for this row was to confirm the engineering option still ships after merging the dev
branch forward, and **not** to rebuild it. Measured on `wk/store` after merging
`origin/claude/zealous-faraday-lsli57`:

```
app/Support/Theme/StorefrontSectionOrder.php          present
themes/stylique/views/main_file.blade.php             @push 10   @stack 1
themes/greentic/views/main_file.blade.php             @push 11   @stack 1
themes/techzonix/views/main_file.blade.php            @push 12   @stack 1
```

Pinned by `tests/Unit/Ui/StorefrontSectionOrderPermutationTest.php`,
`tests/Feature/Storefront/StorefrontSectionOrderRendersTest.php` and
`tests/Support/bin/check-storefront-section-order-live.cjs`. Nothing was changed **at the time this
section was written**.

**UPDATED 2026-12-06.** The sentence that followed read: *"The row stays `PARTIALLY IMPLEMENTED`
because what remains is decision `I18` (Group C), not engineering."* `I18` is answered and built,
and the two lists it was about — each theme's block sequence and its orderable subset — have moved
out of the three templates into `StorefrontSectionOrder::SECTIONS`, which both the templates and
`ThemeCustomizeController::changeOrder()` now read. The `@push`/`@stack` counts above are unchanged
and `StorefrontSectionOrderPermutationTest` still compares the declaration against the templates'
`@push` names in both directions, so the tie to the markup is unchanged; only where the lists are
written has moved. The row stays `PARTIALLY IMPLEMENTED` because what remains is **human
acceptance**, which engineering may not claim — not a decision.

---

## 7. Final dispositions — all 15

| row | group | disposition |
|---|---|---|
| `P03-A-03` | A | Engineering landing; recommend promotion after re-run. **Widened 2026-12-01: the last open axe finding was on ALL THREE themes, not one, and the fix took no owner decision — 8 → 0 driven.** **2026-12-02: TWO OF THE FOUR RESIDUALS ARE DISCHARGED BY MEASUREMENT, AND A FIFTH WAS FOUND AND CLOSED ON THE WAY. (This cell said THREE when it was first written on the same day; two is the count, and getting it wrong in the sentence announcing the measurements is the reason this document asserts figures rather than narrating them.)** (a) the **five-store run happened** -- 232 page loads in ONE run, 0 axe nodes, 0 appearance or direction mismatches, with a negative control reproducing the defect at 2.64:1, so T7 is **MET**; the fixture's store set became reproducible once `APP_ENV=local` was on the recipe (`evidence/p03-fixture-store-set-2026-12-01/`, `evidence/p03-a03-five-store-axe-2026-12-02/`). (b) the active tab's **2px border IS now measured** under WCAG 1.4.11 and it **failed**: 8 of 32 rows at 2.64:1, all stylique, light arms only -- repaired through the same `--brand-ink-on-surface` token the ink already reads, **8 -> 0**, no brand colour and no fill touched (`evidence/p03-a03-tab-border-non-text-2026-12-02/`). (c) **THE FIFTH, found while measuring (b) and not in the original four:** the gallery thumbnail's 1px `border-color` is the same success criterion on the same kind of indicator and was failing the same way -- **8 of 64 rows at 2.64:1**, stylique light arms, repaired through the same token (**8 -> 0 of 64**). The instrument now measures a declared SET of indicators, and its mutation battery found that **four of the six border reverts survived** a 3:1-only test, because techzonix (3.14:1) and greentic (3.08:1) stay above the floor when reverted. Residuals now: product detail on the themeless store (no catalogue -- another lane's), checkout's AJAX order summary (§2.2, an instrument limit no re-run changes), and human visual acceptance (`P03-A-02`, the owner's) |
| `P03-A-04` | A | Engineering complete; the row's own `Gap` field is stale and should be corrected |
| `P03-E-02` | A | Targets written and now **ratcheted** (§2.1 derives every current-state figure from its transcript); **the INP deferral is a recommendation, not an owner decision — raised 2026-12-01 as `J160`**, which is the only thing left in the row |
| `P03-C-03` | B | Owner item: contact details + legal text. No engineering action |
| `P03-D-03` | B | Owner item: native Arabic review. Code samples closed by `GAP-106` — **and this table was right while the traceability row was not: 2026-12-02 found that row's `Actual behaviour` and `Gap` still recording the limb as unexercised, 4 corpus files and 4 test cases later. Corrected, and the two documents are now compared by `Phase03DocsCodeSampleRowIsNotStaleTest`** |
| `P03-D-07` | B | Owner item: human a11y review. Automated coverage is not a pass |
| `P03-A-02` | B | Owner item: visual acceptance. Plus: recommend declaring harnesses manual-by-design |
| `P03-C-02` | **A** | **Engineering done 2026-12-01** — the choice is now a switch and the default is unchanged; the decision is still the owner's. Its "nothing links to it" half was an operator action all along. See `PHASE-03-C-FAMILY-DISPOSITIONS.md` §2 |
| `P03-C-05` | C | Owner decision: content management, and where legal text publishes from |
| `P03-MP-01` | C | ~~Owner decision~~ **ANSWERED 2026-12-02 and both limbs BUILT.** Raised 2026-12-01 as `J112` + `J113`; the owner refused both closes and named a backward-compatible URL strategy, which made the additive locale parameter and the sitemap index the buildable form. *"Neither limb is buildable as written"* was a conclusion about one option, not about the requirement (see §4) |
| `P03-B-06` | C | ~~Owner decision `I18`~~ **ANSWERED AND BUILT 2026-12-06.** Engineering option re-verified as shipping (§6); the declared-tokens half was a theme-data defect, not a decision, and greentic now has the control. Withdrawal declined on the record. **Row still open on human acceptance, linguistic acceptance included** |
| `P03-D-04` | C | Owner decision `I19`: **the names, and nothing else.** Process, tooling, the seeded reviewer permission and per-language delegation all ship; engineering is forbidden to supply the two names and a ratchet now fails if anybody does. Residual has **no engineering component** |
| `CUST-005` | C | ~~Owner decision `J19`~~ **ANSWERED AND BUILT 2026-12-06** (per-store setting, OFF by default; published reviews untouched). Reversal gap named and closed. **Row still open on `Wishlist`'s unmeasured predicate and on human acceptance, linguistic acceptance included** |
| `CUST-003` | D | **Row OPEN on decision `J36`; the defect `GAP-356` inside it is CLOSED and re-verified.** `J38`'s *dynamic filters* half answered in engineering and built 2026-12-06; the synonym dictionary half remains. Not dispositioned away, and not discharged here (§5 Group D) |
| `P03-M0-01` | E | **Register opened 2026-12-01** (`PHASE-03-DECISION-PROVENANCE.md`) and **ratcheted against forgery the same day** — no `D-` id may be minted beside a decision and no cell may claim a ruling that has not happened. Owner ratification of all three (`J75`) is what is left; `Responsible` corrected to the owner |

**Nothing above is recorded as done because a document exists.** Four rows have engineering landing
on this branch and are not promoted; eleven are waiting on the owner and are now, for the first
time, written down as such; one is an open defect; one is a register nobody opened. **TWO rows have
been promoted and both for the same reason, which is the reusable part:** this file's own
requirement (`P03-ACC-05`) and the closeout row (`P03-M7-01`), each because an executable check
covers it **in both directions** — not because a document exists. `P03-M7-01`'s promotion moved
nine ratcheted figures in five documents, and the ratchets named all nine on the first red run.

**A THIRD WAS PROMOTED ON 2026-12-16 AND FOR A DIFFERENT REASON, WHICH IS WHY IT IS STATED
SEPARATELY RATHER THAN ADDED TO THE PAIR ABOVE.** `P03-C-01` moved because the **decision** it was
waiting for had been taken ten days earlier and recorded as `D-21`, while its own label went on
saying `PARTIALLY IMPLEMENTED` — so it is a promotion on a RECORD, not on an executable check of the
requirement, and the executable check in the set (`Phase03OfficialSiteDecisionsStayRecordedTest`)
covers the DECISION staying recorded rather than the pages. **The eleven rows still waiting on the
owner became ten** and group C lost a row; nothing else about this document's reading of Phase 03
changed. **The same reconciliation pass put thirty-one other open rows across every phase to the same
question and promoted none of them**, so this is not the start of a sweep.

**The honest summary for the owner:** Phase 03 is **23 of 38** verified. Of the 15 that are not,
**10 need a decision or a piece of content from you**, 3 are engineering landing now, 1 is an open
defect, and 1 is a bookkeeping artefact that explains several of the others — and that last
one's register was opened on 2026-12-01, so what is left of it is a **twelfth** thing for you:
ratifying the three M0 decisions, one of which engineering answered outside the options the
question offered. Phase 03 is **not
authorised to merge or release**, and nothing here changes that.
