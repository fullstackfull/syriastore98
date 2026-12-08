# Phase 02 §6 — performance baseline comparison

**Generated. Do not edit.** `compare-performance-baselines.cjs` writes this file, and
`--check` plus `PerformanceBaselineComparisonTest` refuse a hand-edited copy — for the
reason this row's own history gives: the hand-written baseline README asserted a screen was
inside the CLS threshold while its data file recorded `0.1182` for it.

- **earlier run:** `2026-11-01T12:03:47.216Z` at commit `401a185cf38bba8be668715578e7762968890b87`
- **later run:** `2026-12-01T02:27:45.891Z` at commit `73c450cc61343663f0b266b4903a832c19318393`

## Comparability, checked before any arithmetic

Each of these fields moves the figures more than this phase's code does, so a per-screen
difference means nothing until all of them are present in both runs and equal between them.

| field | earlier run | later run | |
|---|---|---|---|
| `node` | `v22.23.4` | `v22.23.5` | **differs** |
| `php` | `8.3.6` | `8.3.6` | same |
| `cpus` | `4` | `4` | same |
| `method` | `median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3` | `median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3` | same |
| `debugbarInPage` | **unrecorded** | `false` | **unrecorded** |

### Conditions disclosed but **not gating**

These are recorded and printed for you to weigh; they never refuse a comparison.
A load above which a run is refused would be a number invented before a measurement,
and this one is a single instant of a one-minute average rather than a property of the
run — so it is disclosed and judged rather than compared (`GAP-520`).

| condition | earlier run | later run | |
|---|---|---|---|
| `loadPerCpu` | **unrecorded** | **unrecorded** | **unrecorded** |

## NOT COMPARABLE — and this is the result, not a failure of the tool

No per-screen differences are printed below. Printing them would produce numbers that
look like evidence about this phase and are not, and somebody would quote them.

- the **earlier** run records no `debugbarInPage`, so that field cannot be matched at all
- `node` **differs**: `v22.23.4` against `v22.23.5`

What closes this is one more harness run recording every GATING field above. The load the
machine was under is disclosed rather than gated (`GAP-520`), so it is not a reason any
of these refusals can be blamed on, and a quiet machine is worth having for the figures'
own sake rather than to satisfy the contract.

## Screens seen by each run

- measured by both: **12**
- only by the earlier run: **0**
- only by the later run: **0**

Screens are matched on URL and direction, never on position in the array: a harness that
gains or reorders a screen would otherwise difference one page against another.

