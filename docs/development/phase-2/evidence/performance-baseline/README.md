# Master prompt §6 — the frontend performance baseline

<!-- GENERATED FILE. Do not edit by hand.
     Source: evidence/performance-baseline/baseline.json
     Generator: ../../tools/render-performance-baseline-readme.cjs
     A hand edit fails tests/Unit/Ci/PerformanceBaselineReadmeIsGeneratedTest, which
     exists because the hand-written version of this file disagreed with the data
     file about four figures and reached the opposite conclusion on one threshold. -->

Every number below is read from [`baseline.json`](baseline.json) at render time, so the two
cannot disagree. Regenerate after any run:

```bash
node docs/development/phase-2/tools/measure-performance-baseline.cjs
node docs/development/phase-2/tools/render-performance-baseline-readme.cjs
```

## This run

- **measured at** 2026-12-13T10:13:37.878Z
- **commit** `5808dcb7ae85fbe72feeba108d7282690a1ce77d` on `lane/b-merchant-1797156202`
- **screens** 12 (6 URLs × 2 directions)
- **node** v22.23.5 · **php** 8.3.6 · **cpus** 4
- **method** median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3
- **debugbar in the rendered page** no
- **machine load while measuring** **0.13× the core count** (1/5/15-minute averages 0.50 / 0.52 / 0.32)

> cloud sandbox, php artisan serve, SQLite fixture, no opcache warm, no gzip, no HTTP/2, no CDN. Absolute values are NOT production figures; they are a same-hardware starting point for comparison.

## The comparison §6 asks for

**It cannot happen in this file, and that is a statement of fact rather than a deferral.**
A comparison needs two baselines measured the same way, and the repository holds one at a
time: this one. **The first comparison can therefore only happen at the NEXT run** — at
which point the previous `baseline.json` is the thing to compare against, and it is in git
history for exactly that purpose.

Before quoting any run-to-run difference, check that these fields are identical in both
baselines, because each of them moves the numbers more than this phase's code does:

- `environment.node` — this run: `v22.23.5`
- `environment.php` — this run: `8.3.6`
- `environment.cpus` — this run: `4`
- `environment.method` — this run: `median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3`
- `environment.debugbarInPage` — this run: `false`

And `environment.loadPerCpu` is recorded and
printed for you to weigh, but does **not** have to match: it is a single instant of a
one-minute load average rather than a property of the run, so comparing it would gate a
whole-run difference on a one-moment reading (`GAP-520`). Read it as context for how
much to trust the figures, not as a condition on them.

**This run records every field a comparison needs**, so the next run measured the
same way can be compared with it directly.
The 2026-11-01 run recorded neither `debugbarInPage` nor `branch`, which is why those two
exist at all. That is the honest state of §6: the baseline exists, the harness is
repeatable, and the comparison is owed to the next run.

## Timings, in milliseconds

| screen | dir | TTFB | cold TTFB | FCP | LCP | DCL | load | long tasks |
|---|---|---|---|---|---|---|---|---|
| `dashboard` | ltr | 283 | 884 | 404 | 404 | 745 | 998 | 0 (0 ms) |
| `dashboard` | rtl | 235 | 488 | 336 | 356 | 700 | 978 | 0 (0 ms) |
| `order-list` | ltr | 198 | 324 | 324 | 324 | 399 | 401 | 0 (0 ms) |
| `order-list` | rtl | 225 | 253 | 336 | 336 | 466 | 470 | 0 (0 ms) |
| `product-list` | ltr | 207 | 234 | 360 | 360 | 429 | 435 | 0 (0 ms) |
| `product-list` | rtl | 201 | 205 | 308 | 308 | 382 | 385 | 0 (0 ms) |
| `customer-list` | ltr | 219 | 219 | 356 | 356 | 436 | 438 | 0 (0 ms) |
| `customer-list` | rtl | 185 | 199 | 372 | 372 | 441 | 443 | 0 (0 ms) |
| `coupon-list` | ltr | 215 | 1,340 | 360 | 360 | 448 | 452 | 0 (0 ms) |
| `coupon-list` | rtl | 184 | 192 | 304 | 304 | 368 | 370 | 0 (0 ms) |
| `settings` | ltr | 233 | 193 | 348 | 668 | 401 | 402 | 0 (0 ms) |
| `settings` | rtl | 220 | 171 | 344 | 680 | 401 | 403 | 0 (0 ms) |

## Weight and layout stability

| screen | dir | requests | decoded | transfer | DOM nodes | CLS |
|---|---|---|---|---|---|---|
| `dashboard` | ltr | 67 | 4,870 KiB | 4,808 KiB | 888 | 0.0076 |
| `dashboard` | rtl | 71 | 5,045 KiB | 4,984 KiB | 888 | 0.0049 |
| `order-list` | ltr | 68 | 4,916 KiB | 4,855 KiB | 874 | 0.0227 |
| `order-list` | rtl | 72 | 5,099 KiB | 5,038 KiB | 874 | 0.0509 |
| `product-list` | ltr | 68 | 4,919 KiB | 4,857 KiB | 969 | 0.1007 |
| `product-list` | rtl | 72 | 5,105 KiB | 5,044 KiB | 969 | 0.1052 |
| `customer-list` | ltr | 69 | 4,909 KiB | 4,848 KiB | 735 | 0.0701 |
| `customer-list` | rtl | 73 | 5,087 KiB | 5,027 KiB | 735 | 0.1943 |
| `coupon-list` | ltr | 68 | 4,884 KiB | 4,823 KiB | 651 | 0.1047 |
| `coupon-list` | rtl | 72 | 5,060 KiB | 4,999 KiB | 651 | 0.1057 |
| `settings` | ltr | 60 | 4,763 KiB | 4,699 KiB | 605 | 0.015 |
| `settings` | rtl | 63 | 4,918 KiB | 4,855 KiB | 605 | 0.0061 |

### CLS against the 0.1 "good" threshold

**5 of 12 screen/direction pairs are OVER 0.1:** `product-list` ltr (0.1007), `coupon-list` ltr (0.1047), `product-list` rtl (0.1052), `customer-list` rtl (0.1943), `coupon-list` rtl (0.1057).

This paragraph is computed from `baseline.json` at render time. The hand-written version of
this file claimed a screen was inside the threshold while the data file recorded `0.1182`
for it — which is why the claim is now derived and not typed.

