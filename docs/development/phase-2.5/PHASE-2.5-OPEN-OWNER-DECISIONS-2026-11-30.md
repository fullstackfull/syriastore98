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

---

## 2. `P2.5-F-02` / `GAP-078` — does 24 premium-verified of 295 satisfy the premium objective?

**Already in the package: YES — section `E1`.** Raised here only so this list is complete and so
nobody raises it twice. Nothing new to add except one measurement this workstream took which bears
on it, and which is in §6 of the sweep report rather than here: the merchant admin's own control
inventory and contrast state are now measured per surface, so a second premium pass, if the owner
wants one, can be aimed at named surfaces rather than at a percentage.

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
agree. Engineering cannot write either, because the thing missing is the owner's own words — and a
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
