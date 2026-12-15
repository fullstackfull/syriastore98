# Phase 02 §6 — performance baseline comparison

**Generated. Do not edit.** `compare-performance-baselines.cjs` writes this file, and
`--check` plus `PerformanceBaselineComparisonTest` refuse a hand-edited copy — for the
reason this row's own history gives: the hand-written baseline README asserted a screen was
inside the CLS threshold while its data file recorded `0.1182` for it.

- **earlier run:** `2026-12-01T02:27:45.891Z` at commit `73c450cc61343663f0b266b4903a832c19318393`
- **later run:** `2026-12-13T10:13:37.878Z` at commit `5808dcb7ae85fbe72feeba108d7282690a1ce77d`

## Comparability, checked before any arithmetic

Each of these fields moves the figures more than this phase's code does, so a per-screen
difference means nothing until all of them are present in both runs and equal between them.

| field | earlier run | later run | |
|---|---|---|---|
| `node` | `v22.23.5` | `v22.23.5` | same |
| `php` | `8.3.6` | `8.3.6` | same |
| `cpus` | `4` | `4` | same |
| `method` | `median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3` | `median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3` | same |
| `debugbarInPage` | `false` | `false` | same |

### Conditions disclosed but **not gating**

These are recorded and printed for you to weigh; they never refuse a comparison.
A load above which a run is refused would be a number invented before a measurement,
and this one is a single instant of a one-minute average rather than a property of the
run — so it is disclosed and judged rather than compared (`GAP-520`).

| condition | earlier run | later run | |
|---|---|---|---|
| `loadPerCpu` | **unrecorded** | `0.13` | **unrecorded** |

**COMPARABLE.** Every field the contract names is recorded in both runs and identical,
so the differences below are about what changed between the two commits.

## Screens seen by each run

- measured by both: **12**
- only by the earlier run: **0**
- only by the later run: **0**

Screens are matched on URL and direction, never on position in the array: a harness that
gains or reorders a screen would otherwise difference one page against another.

## Differences, per screen

No verdicts and no thresholds. Phase 02 has never set an LCP, CLS or TTFB target — §6 asks
for a baseline and a comparison, not a budget — so nothing here is called a regression.

| screen | metric | earlier | later | change |
|---|---|---|---|---|
| /dashboard [ltr] | `ttfb` | `193` | `283` | +90 ms |
| /dashboard [ltr] | `fcp` | `360` | `404` | +44 ms |
| /dashboard [ltr] | `lcp` | `360` | `404` | +44 ms |
| /dashboard [ltr] | `domContentLoaded` | `572` | `745` | +173 ms |
| /dashboard [ltr] | `load` | `619` | `998` | +379 ms |
| /dashboard [ltr] | `cls` | `0.01` | `0.008` | -0.002 |
| /dashboard [ltr] | `resources` | `65` | `67` | +2 |
| /dashboard [ltr] | `transferBytes` | `4,871,303` | `4,922,905` | +51,602 bytes |
| /dashboard [ltr] | `domNodes` | `866` | `888` | +22 |
| /order [ltr] | `ttfb` | `134` | `198` | +64 ms |
| /order [ltr] | `fcp` | `308` | `324` | +16 ms |
| /order [ltr] | `lcp` | `308` | `324` | +16 ms |
| /order [ltr] | `domContentLoaded` | `364` | `399` | +35 ms |
| /order [ltr] | `load` | `384` | `401` | +17 ms |
| /order [ltr] | `cls` | `0.029` | `0.023` | -0.006 |
| /order [ltr] | `transferBytes` | `4,937,125` | `4,971,017` | +33,892 bytes |
| /order [ltr] | `domNodes` | `823` | `874` | +51 |
| /product [ltr] | `ttfb` | `175` | `207` | +32 ms |
| /product [ltr] | `fcp` | `332` | `360` | +28 ms |
| /product [ltr] | `lcp` | `332` | `360` | +28 ms |
| /product [ltr] | `domContentLoaded` | `389` | `429` | +40 ms |
| /product [ltr] | `load` | `391` | `435` | +44 ms |
| /product [ltr] | `cls` | `0.059` | `0.101` | +0.041 |
| /product [ltr] | `transferBytes` | `4,933,315` | `4,973,966` | +40,651 bytes |
| /product [ltr] | `domNodes` | `877` | `969` | +92 |
| /customer [ltr] | `ttfb` | `155` | `219` | +64 ms |
| /customer [ltr] | `fcp` | `336` | `356` | +20 ms |
| /customer [ltr] | `lcp` | `336` | `356` | +20 ms |
| /customer [ltr] | `domContentLoaded` | `370` | `436` | +66 ms |
| /customer [ltr] | `load` | `508` | `438` | -70 ms |
| /customer [ltr] | `cls` | `0.027` | `0.07` | +0.043 |
| /customer [ltr] | `transferBytes` | `4,929,616` | `4,964,181` | +34,565 bytes |
| /customer [ltr] | `domNodes` | `683` | `735` | +52 |
| /coupon [ltr] | `ttfb` | `176` | `215` | +39 ms |
| /coupon [ltr] | `fcp` | `416` | `360` | -56 ms |
| /coupon [ltr] | `lcp` | `708` | `360` | -348 ms |
| /coupon [ltr] | `domContentLoaded` | `476` | `448` | -28 ms |
| /coupon [ltr] | `load` | `477` | `452` | -25 ms |
| /coupon [ltr] | `cls` | `0.03` | `0.105` | +0.075 |
| /coupon [ltr] | `transferBytes` | `4,904,505` | `4,938,400` | +33,895 bytes |
| /coupon [ltr] | `domNodes` | `603` | `651` | +48 |
| /setting [ltr] | `ttfb` | `131` | `233` | +102 ms |
| /setting [ltr] | `fcp` | `304` | `348` | +44 ms |
| /setting [ltr] | `lcp` | `600` | `668` | +68 ms |
| /setting [ltr] | `domContentLoaded` | `335` | `401` | +66 ms |
| /setting [ltr] | `load` | `338` | `402` | +64 ms |
| /setting [ltr] | `cls` | `0.005` | `0.015` | +0.01 |
| /setting [ltr] | `transferBytes` | `4,776,171` | `4,811,415` | +35,244 bytes |
| /setting [ltr] | `domNodes` | `583` | `605` | +22 |
| /dashboard [rtl] | `ttfb` | `189` | `235` | +46 ms |
| /dashboard [rtl] | `fcp` | `312` | `336` | +24 ms |
| /dashboard [rtl] | `lcp` | `312` | `356` | +44 ms |
| /dashboard [rtl] | `domContentLoaded` | `524` | `700` | +176 ms |
| /dashboard [rtl] | `load` | `574` | `978` | +404 ms |
| /dashboard [rtl] | `cls` | `0.004` | `0.005` | +0.001 |
| /dashboard [rtl] | `resources` | `69` | `71` | +2 |
| /dashboard [rtl] | `transferBytes` | `5,128,114` | `5,103,923` | -24,191 bytes |
| /dashboard [rtl] | `domNodes` | `866` | `888` | +22 |
| /order [rtl] | `ttfb` | `179` | `225` | +46 ms |
| /order [rtl] | `fcp` | `416` | `336` | -80 ms |
| /order [rtl] | `lcp` | `416` | `336` | -80 ms |
| /order [rtl] | `domContentLoaded` | `481` | `466` | -15 ms |
| /order [rtl] | `load` | `483` | `470` | -13 ms |
| /order [rtl] | `cls` | `0.028` | `0.051` | +0.023 |
| /order [rtl] | `transferBytes` | `5,125,095` | `5,159,081` | +33,986 bytes |
| /order [rtl] | `domNodes` | `823` | `874` | +51 |
| /product [rtl] | `ttfb` | `346` | `201` | -145 ms |
| /product [rtl] | `fcp` | `516` | `308` | -208 ms |
| /product [rtl] | `lcp` | `516` | `308` | -208 ms |
| /product [rtl] | `domContentLoaded` | `685` | `382` | -303 ms |
| /product [rtl] | `load` | `687` | `385` | -302 ms |
| /product [rtl] | `cls` | `0.056` | `0.105` | +0.05 |
| /product [rtl] | `transferBytes` | `5,121,813` | `5,165,422` | +43,609 bytes |
| /product [rtl] | `domNodes` | `877` | `969` | +92 |
| /customer [rtl] | `ttfb` | `187` | `185` | -2 ms |
| /customer [rtl] | `fcp` | `356` | `372` | +16 ms |
| /customer [rtl] | `lcp` | `356` | `372` | +16 ms |
| /customer [rtl] | `domContentLoaded` | `449` | `441` | -8 ms |
| /customer [rtl] | `load` | `451` | `443` | -8 ms |
| /customer [rtl] | `cls` | `0.031` | `0.194` | +0.163 |
| /customer [rtl] | `transferBytes` | `5,112,671` | `5,147,527` | +34,856 bytes |
| /customer [rtl] | `domNodes` | `683` | `735` | +52 |
| /coupon [rtl] | `ttfb` | `197` | `184` | -13 ms |
| /coupon [rtl] | `fcp` | `400` | `304` | -96 ms |
| /coupon [rtl] | `lcp` | `400` | `304` | -96 ms |
| /coupon [rtl] | `domContentLoaded` | `509` | `368` | -141 ms |
| /coupon [rtl] | `load` | `510` | `370` | -140 ms |
| /coupon [rtl] | `cls` | `0.03` | `0.106` | +0.076 |
| /coupon [rtl] | `transferBytes` | `5,085,238` | `5,119,380` | +34,142 bytes |
| /coupon [rtl] | `domNodes` | `603` | `651` | +48 |
| /setting [rtl] | `ttfb` | `197` | `220` | +23 ms |
| /setting [rtl] | `fcp` | `440` | `344` | -96 ms |
| /setting [rtl] | `lcp` | `916` | `680` | -236 ms |
| /setting [rtl] | `domContentLoaded` | `502` | `401` | -101 ms |
| /setting [rtl] | `load` | `503` | `403` | -100 ms |
| /setting [rtl] | `cls` | `0.006` | `0.006` | +0 |
| /setting [rtl] | `transferBytes` | `4,936,056` | `4,971,429` | +35,373 bytes |
| /setting [rtl] | `domNodes` | `583` | `605` | +22 |

