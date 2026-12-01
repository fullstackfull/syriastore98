# `P2.5-B-02` — the per-surface content floor

**Built 2026-12-01.** The per-capture assertion recorded `contentInnerTextLen` and compared it only
against **zero**, so it admitted any capture carrying some text. This compares it against the
surface's own previous **settled** reading.

## What it refuses, proved on the real captures

The case the rule exists for, run end to end against the two real run directories:

| run | gate today (no `--baseline`) | gate with the floor |
|---|---|---|
| the racy sweep (`det1`, 8 cells) | **PASS** — 8 judged, 0 findings | **FAIL** — 2 `content-shrank` |
| the settled sweep (`fx1`, `fx2`, `fx3`, `drift`, `st1`) | PASS | **PASS** — 0 findings, 5 runs |

The two it catches:

```
content-shrank: the landmark rendered 288 characters where a settled run of this same cell
produced 576 -- 288 fewer, 50.0% short.                                   customer__light-en.png

content-shrank: the landmark rendered 2136 characters where a settled run of this same cell
produced 2346 -- 210 fewer, 9.0% short.                                  dashboard__light-en.png
```

**`/dashboard` is the one worth noticing.** Its *control count* was stable at 51 in all three racy
runs, so the determinism check over control counts passed it. Only the text length saw it. A gate
that measured controls alone would still be admitting that capture.

And a floor that fails everything is as useless as one that fails nothing: **five settled runs, 0
findings**, every one of the 13 baselined cells passing the floor it seeded.

## The two tolerances are bounded by measurement, not picked

A tolerance cannot be *derived* to a unique value. What data can do is bound it from both sides:

| | reading |
|---|---|
| **legitimate variation** (lower bound) | **0** — 8 surfaces × 3 settled runs, `contentInnerTextLen` identical to the character (576, 322, 2346, 1567, 1371, 6987, 802, 170); 4 further surfaces re-driven hours later also identical (1331, 1052, 474, 113) |
| **smallest observed defect** (upper bound) | **8.95% / 210 characters** (`/dashboard`) — and 82 characters for `/support_ticket` in the committed evidence |
| **largest observed defect** | 50% / 288 characters (`/customer`) |

The gate sits at **5% AND 16 characters — both must be exceeded.** The percentage keeps it
proportionate on a 6,987-character kanban board; the absolute floor stops a 5% rule firing on a
170-character surface where 5% is eight characters and a changed digit or a pluralisation could
cross it. 16 is five times more sensitive than the smallest defect observed. Both figures are in
the source so a later reader can tighten them against new readings.

**It is asymmetric, which is the defect's own shape.** The failure is content *missing*. Content
*added* is ordinary work on an operator screen, so a reading above the baseline is never a finding —
which is why `/support_ticket` growing from a contaminated 92 to a correct 174 passes rather than
reddening.

## The obvious baseline source is contaminated, and that is why there is a builder

Seeding from the 244 sidecars committed earlier on 2026-12-01 would **bake the defect in**. Those
were taken by the sweep that waited `load` plus a flat 400 ms. Measured afterwards,
**`support_ticket__light-en` reads 92 there against a settled 174** — that cell's expectation would
be 47% too low and the gate permanently lenient on it. Because the rule is asymmetric that is a
failure to *catch* rather than a false alarm — the safe direction — but it is still wrong.

So `build-capture-baseline.php` refuses a run it cannot show to be settled. It checks the two things
it can:

- the run's `measurements.json` must carry the `unsettled` key, which only the post-fix sweep
  writes. **Verified: it refuses `det1` by name** rather than averaging it in;
- `unsettled` must be empty — a cell still moving at the ceiling was measured mid-flight.

Merging is additive and never silent: a larger settled reading **raises** a stored one (the old one
was short, which is the defect), a smaller one is **refused and not written**, and both are printed.

The gate refuses an empty baseline too (`exit 2`), because a baseline that loaded nothing would make
the floor silently inert — the one failure mode this whole mechanism exists to avoid.

## What it still cannot see

1. **A surface whose content shrank legitimately.** Removing a column, retiring a filter or
   shortening a label all look exactly like an under-populated capture. The rule cannot tell them
   apart and does not try: the disposition is to re-run the builder, which *raises* nothing and
   **refuses** the lower reading by name, so a human reads the refusal and decides. That is
   deliberate — auto-lowering a baseline would let the floor erode one legitimate change at a time.
2. **A first capture, with no previous reading.** Counted and printed as `cells with no baseline`,
   never passed silently and never failed. Both other dispositions are wrong: refusing would redden
   every new surface on the day it is added, passing quietly would let coverage rot.
3. **The 231 cells of the committed 244 that are not `light-en`.** The baseline holds **13** cells,
   all `light-en`, because those are the only ones with a settled reading. A full baseline needs one
   settled sweep; until then the other cells report as unbaselined rather than as passing.
4. **A capture that is short by less than 5% or 16 characters.** By construction. A page missing one
   ajax row out of forty is inside the tolerance.
5. **A page whose ajax arrived but wrong** — the right *volume* of the wrong content. Length is a
   magnitude, not an identity. `contentSha256` is already in every sidecar and would be the
   instrument for that, but it cannot tolerate any legitimate change at all, so it is a different
   rule with a different cost and is not attempted here.
6. **Anything outside the landmark.** The reading is the content region only, so a sidebar or header
   that failed to populate is invisible to it.
7. **A surface that is short in every run**, including the one that seeded its baseline. The floor
   compares a cell to its own past, so a consistently-broken cell is consistently accepted. That is
   what `empty-content`, `wrong-route` and the rest are for, and it is why this rule is an addition
   to them rather than a replacement.

## Reproducing it

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh &
node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
  --base http://127.0.0.1:8931 --combos light-en --label settled --out /tmp/settled
php docs/development/phase-2.5/tools/build-capture-baseline.php /tmp/settled \
  --merge docs/development/phase-2.5/evidence/capture-baseline/merchant-admin-light-en.json \
  --out   docs/development/phase-2.5/evidence/capture-baseline/merchant-admin-light-en.json
php docs/development/phase-2.5/tools/verify-capture-assertions.php <evidence-dir> \
  --baseline docs/development/phase-2.5/evidence/capture-baseline/merchant-admin-light-en.json
```

`tests/Unit/Ui/CaptureAssertionVerdictTest` — 28 tests, 51 assertions, every figure in the new cases
a reading rather than an invention. `tests/Support/bin/mutate-p25-b02-content-floor.py` — **12
mutants, ALL CAUGHT**, moving both thresholds in both directions.
