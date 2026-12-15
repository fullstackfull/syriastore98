# Contrast and bilingual measurement — the five W6 control views, 2026-12-02

**PASS. 0 contrast findings over a measured population of 1,660 text readings, 48 control labels and
88 badge dots, in all four combinations, with `APP_DEBUG` OFF.**

## What was measured

| | |
|---|---|
| instrument | `tests/Support/bin/measure-control-views-live.cjs` — the existing control-views harness, not a copy of it |
| routes | `/platform/release-notes`, `/merchant-release-notes`, `/my-features`, `/platform/documentation`, `/platform/maintenance` |
| combinations | `light-en`, `dark-en`, `light-ar`, `dark-ar` |
| cells | **20 of 20** |
| premise failures | **0** |
| `APP_DEBUG` | **off**, asserted per cell as `phpdebugbar` roots = 0 |
| instrument control | **CAUGHT per combination**, both arms — a known-bad 1.6:1 text pair and a 1.2:1 badge dot injected before any cell |
| tightest text margin | **4.642:1** against a 4.5 floor — `dark-en /merchant-release-notes`, `a.ss-link` |
| tightest badge dot | **7.095:1** against a 3 floor — `light-en /platform/release-notes` |

`run.txt` is the full output; `measurements.json` carries every cell.

## Why the instrument is the existing one

`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` records what a duplicated harness cost: one that copied
`contrast()` and a settler *"measured one of those surfaces three different ways in one browser while
the verdict stayed green"*. So the harness gained three backward-compatible arguments — `--routes`,
`--db` and `--with-notice` — each defaulting to its existing behaviour, rather than a second copy of
its 200-line compositing walk. The thing most worth not re-earning is its **per-combination negative
control**, which is why "0 findings" here means 0 of 1,660 rather than 0 of nothing.

## The RTL combinations are confirmed live, not mislabelled LTR ones

The tightest-margin lines in the two `*-ar` cells name **Arabic strings** — `"الرئيسية"`,
`"الميزات في حسابك"`, `"المعاينة أنشئ حسابك"` — so the Arabic really rendered rather than an
English page under an `ar` label. The harness additionally asserts `dir` on `<html>` per cell and
fails the cell if it disagrees with the pass.

## Two things this run found in its own setup, recorded because both failed quietly

1. **`--with-notice 0` left the verdict's arithmetic wrong.** The expected cell count was
   `combos × (routes + 1)`, where the `+1` is the injected component cell the flag deliberately does
   not produce — so a clean five-route run measured 20 cells, was compared against 24, and printed
   **FAIL with zero findings and zero premise failures**. It failed in the SAFE direction, which is
   exactly why it would have survived: the next reader would have read 20-of-24 as four missing
   measurements. Corrected, and the comment says so.
2. **The preview-state tool refuses any database whose filename is not the dev fixture's**, which is
   a guard worth keeping rather than weakening. The run therefore uses a **copy** named
   `p2dev.sqlite` in its own scratch directory — a different inode from `database/p2dev.sqlite`,
   measured — so nothing is written to the fixture that this lane's read-only historical baseline
   shares with it by symlink.

## What this does NOT establish

- **Human acceptance.** A measurement is not an acceptance; `P06-08` bars a register row from
  VERIFIED COMPLETE on an automated figure alone.
- **Whether the Arabic LAYOUT reads well.** Contrast in RTL is measured; whether the screens read
  well to a person who reads Arabic is not a ratio and was not measured.
- **The merchant banner on a merchant's own screens.** The maintenance banner is included from the
  merchant layout and is measured on the operator's own screens here. Seeing it above a real
  merchant's dashboard, order list and product form still needs a person.
- **A real MySQL.** Every migration in this change was applied to a SQLite copy of the dev fixture
  (all five, clean). Nothing here is a MySQL schema check.
