# Phase 2.5 — the decisions this workstream refused to take for the owner (2026-11-30)

**What this file is.** A staging list, raised by the PREMIUM-UI workstream on 2026-11-30 while
closing the Phase 2.5 rows whose remaining limb was a MEASUREMENT. Each entry below is a limb that
is **not** a measurement: it needs a judgement engineering must not make. They are written here
rather than straight into `docs/development/OWNER-DECISION-PACKAGE.md` because that file's ids are
allocated at integration — `OwnerDecisionPackageIntegrityTest` exists because two workstreams once
drafted a `J16` in the same hour and git would have merged both without a conflict. The integrator
assigns the ids.

**What this file is NOT.** It is not a status report and it is not a second plan. Every row names
the traceability row it closes, what is already decided, and the options with their measured cost.
Nothing here is an engineering recommendation dressed as a question.

---

## 1. `P2.5-F-03` — the surviving decorative emoji flag

**Already in the package?** No.

**The requirement.** `ACCOUNT-HANDOFF.md §10`, owner premium bar: **"No emojis as interface
icons."** The engineering refutation that closed this finding cited
`PHASE-02-MASTER-EXECUTION-PROMPT.md`, which has no such rule — the wrong document. Re-checked
against §10 as the row asks.

**What is actually there, read in the code today.** `resources/views/reports/order_country_Report.blade.php`
sets `flagType: 'emoji'` in its `svgMap` options, and the map element it configures carries
`aria-hidden="true"`. The emoji appears in the map's hover tooltip beside a country name. So it is
**sighted-only decoration inside a tooltip**, not the icon of a control: no screen reader ever
reaches it, and no button or link is identified by it. Whether that is "an interface icon" is the
judgement nobody has made, and it is the whole question.

**The three options, with what each costs — measured, not estimated.**

| | option | what it costs |
|---|---|---|
| (a) | **Local flag assets.** The vendored `public/assets/js/svgMap.min.js` renders an `<img src>` from `options.flagURL` when `flagType` is `'image'`. Its default `flagURL` is `https://cdn.jsdelivr.net/gh/hjnilsson/country-flags@latest/svg/{0}.svg` — **a host this repository does not allow**, and `ClaudeConfigurationTest::test_the_design_skills_declare_every_external_host_they_reference` ratchets new hosts so CI would stop on it. Local assets therefore mean committing one SVG per country into `public/` and overriding `flagURL` to an `asset()` path. No new host; a new ~250-file asset family nothing else uses. |
| (b) | **Drop the flag.** Measured in the vendored script: the flag `<img>`/emoji is written only in the `'image'` and `'emoji'` branches, so any other `flagType` leaves an empty flag container in the tooltip. One line changes; the tooltip loses a decoration and keeps the country name and the figure. |
| (c) | **Record it as an accepted exception**, on the ground that the element is `aria-hidden="true"` and the emoji identifies no control. One line in the decision register; no code changes. |

**Engineering takes none of these**, because (a) and (c) each read the owner's rule differently and
that reading is the owner's.

**RE-READ AT HEAD, 2026-12-01, and still exactly true:** `flagType: 'emoji'` is still in
`order_country_Report.blade.php`'s `svgMap` options and the map element still carries
`aria-hidden="true"`. The question has not been overtaken by a change; it is still live and still
the owner's.

---

## 2. `P2.5-F-02` / `GAP-078` — does 24 premium-verified of 295 satisfy the premium objective?

**Already in the package: YES — section `E1`.** Raised here only so this list is complete and so
nobody raises it twice. Engineering still takes nothing.

**UPDATED 2026-12-01 — THE DENOMINATOR "295" IS NOT THE ONE THE QUESTION NEEDS, and the measured
one is smaller and more useful.** The row asks whether **24 of 295 (8.1%)** satisfies the premium
objective. 295 is the surface INVENTORY, which counts modals, components, parameterised routes,
module-gated screens and operator screens alongside merchant pages. Measured against the 61
merchant-admin page surfaces the sweep actually drives and renders:

| | |
|---|---:|
| PREMIUM VERIFIED rows in the coverage matrix | 24 |
| of those, page surfaces among the 61 swept | **8** |
| the other 16 | 2 modals · 5 components (at pseudo-routes like `/partial/component`) · 4 module-gated lists (`/tag`, `/flash-sale`, `/testimonial`, `/faqs`) · 3 parameterised routes (`/attribute-option/{id?}`, `/coupon/{coupon}`, `/change-store/{id}`) · `/product-question` · `/product.list` · the dashboard KPI region |
| **so, of the merchant-admin pages that render** | **8 PREMIUM VERIFIED, 53 not** |

Neither 8.1% nor 13% is the answer to the owner's question, which is why **the surfaces are named
below instead**. Two small data-quality findings fell out of the intersection and are worth a
line: the matrix's route column holds `/dashboard)` with a stray parenthesis and `/product.list`,
which is a route NAME rather than a URI.

**THE AIMING LIST.** All 61, ordered by how few controls the screen has — because a thin screen is
where a composition redesign has the most to change, and "layout, information hierarchy, spacing"
is what the owner's bar asks for. Exact counts, no percentage, no sample. The `targets under 44px`
column is the owner's own floor, measured per surface.

| surface | premium verified | page controls (all/visible) | targets under 44px |
|---|---|---:|---:|
| `/merchant-announcements` | no | 1/1 | 0 |
| `/support-access` | no | 1/1 | 0 |
| `/theme-customize` | no | 1/1 | 0 |
| `/deliveryboy` | no | 2/2 | 1 |
| `/finance/unreconciled-captures` | no | 3/3 | 1 |
| `/recovery-queue` | no | 4/4 | 3 |
| `/finance-reports` | no | 5/5 | 4 |
| `/Status-reports` | no | 6/6 | 5 |
| `/top-all-reports` | no | 6/6 | 5 |
| `/warehouses/stock` | no | 7/7 | 5 |
| `/order-country-reports` | no | 8/8 | 7 |
| `/reports` | no | 8/8 | 7 |
| `/stores/create` | no | 8/5 | 4 |
| `/customer-segments` | no | 9/9 | 8 |
| `/order-reports` | no | 9/9 | 8 |
| `/order-reports-data` | no | 9/9 | 8 |
| `/warehouses` | no | 9/9 | 8 |
| `/customer/create` | no | 11/11 | 9 |
| `/verification` | no | 11/11 | 10 |
| `/Brand-order-sale-reports` | no | 12/11 | 10 |
| `/blog` | no | 12/11 | 10 |
| `/blog-category` | no | 12/11 | 10 |
| `/category-order-sale-reports` | no | 12/11 | 10 |
| `/contacts` | no | 12/11 | 10 |
| `/menus` | no | 12/11 | 10 |
| `/pages` | no | 12/11 | 10 |
| `/product-order-sale-reports` | no | 12/11 | 10 |
| `/shipping` | no | 12/11 | 10 |
| `/shipping-zone` | no | 12/11 | 10 |
| `/support_ticket` | no | 12/11 | 10 |
| `/deliveryboy-list` | no | 13/12 | 11 |
| `/analytics` | no | 15/15 | 14 |
| `/customer-grid` | no | 15/14 | 13 |
| `/taxes` | no | 17/16 | 15 |
| `/newsletter` | no | 18/16 | 15 |
| `/merchant-help` | no | 20/20 | 19 |
| `/finance/withdrawals` | no | 21/9 | 7 |
| `/users` | no | 22/10 | 8 |
| `/coupon` | no | 23/21 | 20 |
| `/order/create` | no | 27/24 | 21 |
| `/setting` | no | 28/26 | 10 |
| `/product-list` | no | 31/20 | 18 |
| `/customer` | no | 37/35 | 34 |
| `/app-setting` | no | 38/13 | 7 |
| `/stock-report` | no | 44/16 | 12 |
| `/stock-reports` | no | 44/21 | 17 |
| `/dashboard` | no | 51/40 | 34 |
| `/product` | no | 65/62 | 61 |
| `/order-grid` | no | 82/81 | 80 |
| `/finance` | no | 84/14 | 13 |
| `/order` | no | 94/91 | 90 |
| `/order-kanban` | no | 176/175 | 173 |
| `/product/create` | no | 651/64 | 61 |
| `/merchant-notifications` | **yes** | 2/1 | 0 |
| `/profile` | **yes** | 12/11 | 8 |
| `/product-attributes` | **yes** | 22/21 | 20 |
| `/product-label` | **yes** | 25/24 | 23 |
| `/category` | **yes** | 26/25 | 24 |
| `/product-brand` | **yes** | 28/27 | 26 |
| `/roles` | **yes** | 30/27 | 26 |
| `/user-list` | **yes** | 30/29 | 28 |

**What this does and does not settle.** It gives the owner a named, measured list to aim a second
premium pass at, and it corrects a denominator. It does NOT answer whether 8 of 61 — or 24 of 295 —
satisfies "Premium Merchant Experience", and nothing here attempts to: that is the judgement `E1`
carries.

---

## 3. `P2.5-H-03` — the owner's visual acceptance is asserted by two documents and contradicted by a third

**Already in the package?** No.

Three records disagree and all three are in the repository:

- `PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md` (2026-11-12), header: *"No design is marked approved,
  here or anywhere else"*; §6: the 12 corrected surfaces *"are presented for the owner's decision"*
  and the 12 the owner found acceptable *"remain unsigned too"*.
- `PROJECT-STATE.md` (2026-11-16): *"All 24 Premium surfaces were visually accepted by the owner
  after thirteen corrections"*, and the phase marked *"COMPLETE, owner-visually-accepted"*.
- `PHASE-2.5-DECISION-REGISTER.md` ends at **D-42** (2026-11-04). No entry records an acceptance.

**What is needed:** the owner's visual acceptance recorded as a dated decision-register entry
**quoting the owner**, and `PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md §6` amended so the two documents
agree.

**RE-CHECKED 2026-12-01:** still nothing. `grep -rn "D-43"` over the Phase 2.5 decision register
returns nothing, and no verbatim 2026-11-12 owner directive appears in the register or in
`OWNER-DECISION-PACKAGE.md`. Not overtaken by events; still blocked on the owner's own words. Engineering cannot write either, because the thing missing is the owner's own words — and a
workstream typing them would defeat the control rather than satisfy it, which is the same shape as
`E3`'s security attestation.

---

## 4. `P2.5-H-04` — 13 of the 24 premium surfaces are recorded CHANGED and have no pixel before/after

**Already in the package?** No.

`PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §4` offers the reconstruction and makes it an owner
request: *"A genuine pixel before/after is reconstructible for any of the fourteen changed surfaces
by checking out the pre-change view from git and re-driving it… Name the surfaces you want it for."*
No request is recorded. 56 before-captures exist for the 14 surfaces touched in the correction
round; **none** exists for the 13 recorded CHANGED.

**The choice:** name the surfaces you want reconstructed, or record that the measurements suffice.
The reconstruction is now cheaper than when the package was written — this workstream has a
working baseline checkout of the Phase-02-accepted tree served beside the current one, and
`measure-merchant-admin-sweep.cjs` drives either — so this is a decision about what the owner wants
to see, not about feasibility.

**UPDATED 2026-12-01 — FOUR OF THE THIRTEEN ARE NOW DONE, so the question is smaller and better
informed.** `evidence/h04-premium-before-after-2026-12-01/`: Brand list, Product label list, Own
profile and Notifications, before and after, 8 captures each with its sidecar, the capture gate
PASS, and the measurements beside the pixels — contrast findings **20 in 7 groups → 0**, nameless
controls **16 → 0**. Two constraints the owner should know before choosing:

1. **One combination, not four.** The 2026-11-02 tree had no server-side dark theme and did not
   derive direction from the user's language, so `light-en` is the only combination that EXISTS on
   the before side. No decision can produce a dark or Arabic "before" for it.
2. **The other nine cannot be page-captured, for four different reasons** — HTTP 500 on the before
   tree (Product list); four WorkDo module surfaces the dev fixture holds no activation for (FAQ,
   Tag, Flash sale, Testimonial); two modals; two components. Full per-surface account in the
   evidence README.

So the remaining decision is three concrete questions rather than one open-ended one: should the
fixture activate the four module surfaces; are the two modals and two components wanted through
the modal and fragment harnesses; and is HTTP 500 on the before tree an acceptable answer for
Product list?

---

## 5. `P2.5-A-04` — the merge to both mains has no cited authority

**Already in the package?** No.

The Phase 2.5 register's last entry (D-42, 2026-11-04) records the state *"no merge to `main`"*.
`PROJECT-STATE.md` records both mains **at** the Phase 2.5 merge (Laravel `4e878b8d` / PR #134,
Flutter `cbf6283f` / PR #9). The authorising owner integration decision of 2026-11-12 survives only
as engineering prose. **What is needed:** that directive's text, so it can be registered as D-43.
This is the silent-drift failure the register exists to prevent, and it can only be closed by the
owner supplying or confirming the words.

**RE-CHECKED 2026-12-01: the register still ends at D-42 and no D-43 exists.** Measured, not
carried forward — the integrator's standing warning is that a stale row bullet is what makes a
closed item look open, and the reverse is just as possible.

---

## 6. Rows this workstream did not touch, and why

| row | why not |
|---|---|
| ~~`P2.5-E-02`, `P2.5-E-03`, `P2.5-E-07`~~ | **THIS LINE WAS WRONG AND THIS WORKSTREAM WROTE IT.** Read on 2026-12-01, all three have a MEASUREMENT as their remaining limb, not a decision — E-03's next action was literally "run the two finance money test classes", E-02's was "find or produce the D-42.2 closure record", and E-07's is "run GAP-167's census over every `getCurrentStore()` caller". Classifying them here without reading their rows is the same stale-bullet failure the integrator reports six times in a day. **E-02 and E-03 are now VERIFIED COMPLETE** by measurement (see the traceability rows and `tests/Unit/Security/D422SettingsWriterAndReportTest.php`, `tests/Unit/Ui/MoneyDisplayOnlyBoundaryTest.php`), and **E-07's census is DONE** — 4 financial write paths in D-42.7's scope, all four fail closed, 9 more money methods outside its mechanism, none unguarded on the fallback, D-42.7's stop condition not triggered (`PHASE-2.5-E-07-FINANCIAL-WRITER-CENSUS.md`). **What is left of E-07 is only the GAP-218 audience half** — whether the operator should be ADMITTED to the abandoned-cart show and send legs with an explicit selection, rather than merely refused without one — and that one genuinely is the owner's, carried in the package through `GAP-218`. |
| `P2.5-I-02` (`GAP-270`) | Flutter evidence. The Flutter workstream owns it; the package carries it as `J12`. |
| `J15` / `GAP-300` | the storefront focus ring. A separate workstream owns the storefront, and `GAP-300` is already in the package. |
| `P2.5-B-01`'s DUPLICATE state, `P2.5-B-03`'s three unmeasured out-of-scope rows | owner-scope questions outside this workstream's lane; recorded here so they are not mistaken for closed. |

---

## 7. One correction this workstream makes rather than escalates

`P2.5-G-03` and `web-closure-frag-2026-11-10/README.md` both say the fragment directory's
`after/measurements.json` records **6** surfaces of 29. **It records ONE.** The six-surface version
existed at `78e14d033`; `f9424503c` — itself an audit commit — overwrote it with the
`--only finance-payment-status-inline` run, so the real gap was **28 of 29 attested-but-not-preserved,
not 23**. That is a measurement, not a decision, and it is corrected in the same change that closes
the row.

**CLOSED 2026-12-01.** The unfiltered run was done: `evidence/frag-unfiltered-2026-12-01/`, 27 of
29 surfaces, 107 captures, 107 per-capture sidecars, 0 capture-assertion findings, and a
`measurements.json` recording all 27. The two not captured are reported with their readings rather
than dropped. Disposition: **27 evidenced, 2 captures-only with a named reason.**

---

## 8. NEW, 2026-12-01 — a target-size census that needs a density decision, not a defect fix

Measured by the four-combination merchant-admin sweep (244 of 244 cells, `APP_DEBUG` off):
**4293 small-target findings against the owner's 44px floor, in 121 distinct signatures.** Of
those, **656 findings in FIFTEEN signatures** are also under WCAG 2.5.8's 24px AA floor. The exact
per-signature counts are in `PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md` §6; the largest are:

| signature | findings | surfaces |
|---|---:|---:|
| `input.select-row` | 152 | 11 |
| `a.ss-board__card-id` | 112 | 1 |
| `a.ss-link` | 92 | 5 |
| `input` | 84 | 21 |
| `button.btn.dropdown-toggle` | 56 | 2 |

**Why this is a decision.** Raising a row-selection checkbox to 24px, let alone 44px, makes every
merchant table taller — fewer orders per screen on the busiest surfaces in the product. WCAG 2.5.8
exempts a target whose size is constrained by the line-height of surrounding text, which covers part
of the `a.ss-link` population and none of the checkboxes. So the options are:

1. raise the 15 under-24px signatures to the AA floor and accept taller tables;
2. raise only the controls that are not inline text (the checkboxes and the dropdown toggles),
   leaving the inline links under the WCAG exception;
3. record the current sizes as an accepted exception against the owner's 44px bar, with the census
   above as the measurement.

**Nothing was changed for this.** The figures are exact counts, not a percentage and not a sample,
and they are reported rather than silently fixed or silently dropped.

---

## 9. NEW, 2026-12-01 — two FIXTURE decisions that keep re-reading as product findings

Neither is a product defect and neither is engineering's to take unilaterally, because the dev
fixture database is shared: `/home/user/wt/prem-before/database/p2dev.sqlite` is a SYMLINK to the
current tree's, so a permission or activation change moves what EVERY lane's harness run measures.

**(a) The dev merchant does not hold `Show Customer`.** Measured in the fixture: `Show Customer` 0
rows, `Manage Customer` 1. So `/customer-grid`'s cart link — which is inside
`@permission('Show Customer')` — renders for nobody in any harness run, and the control inventory
reports it as a capability LOSS against the 2026-11-02 tree, where the same link was ungated. The
loss is a permission gate working correctly; the inventory is right to flag it and the explanation
has to be repeated every time. **Either** grant the fixture merchant `Show Customer`, so the
inventory stops flagging a gate as a loss, **or** accept that every future inventory carries the
same footnote.

**(b) Four module surfaces are unreachable for the dev merchant.** FlashSale, Testimonial, Tag and
FAQ hold no activation, so `/flash-sale`, `/testimonial`, `/tag` and `/faqs` redirect — which is
why four of `P2.5-H-04`'s thirteen CHANGED surfaces cannot be page-captured. **Either** activate
the four for the fixture merchant, which makes them capturable and brings four more surfaces into
every sweep, **or** accept that those four premium surfaces have no pixel before/after.

Both are one command. Both change the baseline every other measurement is taken against, which is
the only reason they are here rather than done.
