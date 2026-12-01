# The merchant sweep's control counts were racy, and `/customer` proved it

**2026-12-01. 48 readings over 8 surfaces. `control-counts.json` holds every one.**

The support lane measured a non-deterministic coverage bug in a sibling harness: three runs of the
same engine over `/setting` counted **15, 15, 13** controls, with the verdict stable at 0 findings
in every run. A run can examine two fewer controls and still print PASS.

`measure-merchant-admin-sweep.cjs` had the same shape — `waitUntil: 'load'` then a flat
`waitForTimeout(400)` — and **`P2.5-F-04`'s entire evidence is a control count**, so the question is
not academic. Three identical runs over the eight surfaces the inventory's conclusion depends on
(its seven capability-loss surfaces, plus `/setting`):

| surface | run 1 | run 2 | run 3 | |
|---|---:|---:|---:|---|
| `/customer` | **16** | **37** | **16** | **RACY** |
| `/customer-grid` | 15 | 15 | 15 | stable |
| `/dashboard` | 51 | 51 | 51 | stable |
| `/order-grid` | 82 | 82 | 82 | stable |
| `/order-kanban` | 176 | 176 | 176 | stable |
| `/order/create` | 27 | 27 | 27 | stable |
| `/setting` | 28 | 28 | 28 | stable |
| `/users` | 22 | 22 | 22 | stable |

The 21 controls that came and went are exactly the ajax table's payload: three row checkboxes,
three `Select row` checkboxes, three account-status toggles, three delete buttons, three timeline
links, three customer-name links, `Previous` and `Next`. **Two of three runs measured an empty
grid.**

In a before/after control inventory that is worse than a wrong number. A surface read unpopulated
on one side and populated on the other reports a 21-control capability **loss** that does not
exist — or hides a real one behind a spurious gain.

## Three of the four "unstable" surfaces were a false alarm, and the distinction matters

An exact-key comparison first called `/order-grid`, `/order-kanban` and `/users` unstable too. They
are not: their keys carry a `Crypt::encrypt()` id whose IV is random per render, so
`/order-view/eyJpdiI6...` differs every time while the **count** is identical. That is the known
per-render encrypted id `diff-control-inventory.py` grew its key levels for. Only `/customer`
changed what it actually measured.

## The obvious repair made it worse, and only re-measuring said so

First attempt: wait until the interactive-element count is *unchanged across two consecutive
samples*. That took `/setting` from a stable 28 to a stable **25** — because the condition is
satisfied **before the ajax starts**. Nothing has arrived, nothing changes between two samples
250 ms apart, "settled" — and it returned sooner than the flat 400 ms it replaced.

**Stability is not completion. A quiescence test with no floor measures the quiet before the work.**

## The condition that works is three things, and one of them is inert

1. **A floor** — at least 900 ms, so the quiet before the first XHR cannot be read as the quiet
   after the last one.
2. **No ajax in flight** — counted in Node from `request`/`requestfinished`/`requestfailed`,
   filtered to `xhr` and `fetch`.
3. **The measured quantity has stopped moving** — the interactive-element count equal across
   **three** consecutive samples, not two.

Bounded at 8 s, and a surface still moving at the ceiling is reported as `unsettled` by name and
counted, so a genuine never-settles page is visible instead of quietly becoming a short read again.

**Condition 2 is inert on these eight surfaces, measured.** Disabling it alone and re-running three
times gives every count identical and `/customer` stable at 37 — so the floor and the three-sample
stability are what fixed this. It is kept because it is the only arm that would catch an XHR
arriving *after* three stable samples (a response slower than 750 ms), which none of these eight
has and another surface may. It is recorded as inert because this project has twice shipped an
inert change that read as a finished one.

## After the fix: 48 readings, every one stable, every one equal to the published inventory

Both sides re-measured — the after tree on port 8931 and the 2026-11-02 `prem-before` checkout on
8932, docroots verified distinct (`store-syria-ds.css` parses to 809 rules on one and 536 on the
other), one state tool and one fixture driving both via `--repo`.

| surface | before ×3 | published *controls before* | after ×3 | published *controls after* |
|---|---|---:|---|---:|
| `/customer` | 35 / 35 / 35 | 35 | 37 / 37 / 37 | 37 |
| `/customer-grid` | 17 / 17 / 17 | 17 | 15 / 15 / 15 | 15 |
| `/dashboard` | 53 / 53 / 53 | 53 | 51 / 51 / 51 | 51 |
| `/order-grid` | 90 / 90 / 90 | 90 | 82 / 82 / 82 | 82 |
| `/order-kanban` | 196 / 196 / 196 | 196 | 176 / 176 / 176 | 176 |
| `/order/create` | 27 / 27 / 27 | 27 | 27 / 27 / 27 | 27 |
| `/setting` | 28 / 28 / 28 | 28 | 28 / 28 / 28 | 28 |
| `/users` | 22 / 22 / 22 | 22 | 22 / 22 / 22 | 22 |

**8 of 8 on both sides, 0 unsettled, every figure equal to
`control-inventory-per-surface.md`.** So `P2.5-F-04`'s published numbers were never wrong — the
race could have corrupted them and did not. What changes is that they are now reproducible by
design instead of by luck.

## And this decides something for `P2.5-B-02`

`B-02`'s open question is whether to re-capture the matrix's 249 verified rows under the new
per-capture assertion, or accept the existing captures now that the mechanism exists.

**The under-populated `/customer` capture PASSES that assertion.** Its sidecar reads
`contentInnerTextLen: 288` against the populated render's `576` — both greater than zero, the
landed route is right, the title is right, the theme and direction are right, the landmark is
found. Every check the assertion makes is satisfied by a photograph of an empty grid.

So re-capturing under the current assertion would **not** catch this class of defect, and the
choice is not "re-capture and be safe" versus "accept and carry risk". It is in the row.

## Reproducing it

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh &            # the after tree
SET='/setting,/order-kanban,/customer-grid,/dashboard,/order-grid,/order/create,/customer,/users'
for N in 1 2 3; do
  node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
    --base http://127.0.0.1:8931 --surfaces "$SET" --combos light-en --label "r$N" --out /tmp/r$N
done
```

The before side is the same command against a server started from `/home/user/wt/prem-before`
with `--repo /home/user/wt/prem`. That tree's own `serve-dev.sh` predates the `PORT` override and
`cd`s to its own root, so invoking **prem's** copy from prem-before serves **prem** — caught here by
reading `/proc/<pid>/cwd` and the stylesheet's rule count before trusting a number, which is the
check that exists for exactly this.
