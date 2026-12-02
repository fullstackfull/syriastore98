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

- **measured at** 2026-12-01T02:27:45.891Z
- **commit** `73c450cc61343663f0b266b4903a832c19318393` on `wk/comm`
- **screens** 12 (6 URLs × 2 directions)
- **node** v22.23.5 · **php** 8.3.6 · **cpus** 4
- **method** median of 3 runs after discarding 1 warm-up navigation; CLS is the worst of the 3
- **debugbar in the rendered page** no
- **machine load while measuring** **unrecorded** — several lanes work this repository at once in separate worktrees, so a run taken under another lane's test suite is not comparable with a quiet one, and this run cannot say which it was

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
| `dashboard` | ltr | 193 | 577 | 360 | 360 | 572 | 619 | 0 (0 ms) |
| `dashboard` | rtl | 189 | 223 | 312 | 312 | 524 | 574 | 0 (0 ms) |
| `order-list` | ltr | 134 | 169 | 308 | 308 | 364 | 384 | 0 (0 ms) |
| `order-list` | rtl | 179 | 133 | 416 | 416 | 481 | 483 | 0 (0 ms) |
| `product-list` | ltr | 175 | 205 | 332 | 332 | 389 | 391 | 0 (0 ms) |
| `product-list` | rtl | 346 | 176 | 516 | 516 | 685 | 687 | 0 (0 ms) |
| `customer-list` | ltr | 155 | 194 | 336 | 336 | 370 | 508 | 0 (0 ms) |
| `customer-list` | rtl | 187 | 122 | 356 | 356 | 449 | 451 | 0 (0 ms) |
| `coupon-list` | ltr | 176 | 136 | 416 | 708 | 476 | 477 | 0 (0 ms) |
| `coupon-list` | rtl | 197 | 309 | 400 | 400 | 509 | 510 | 0 (0 ms) |
| `settings` | ltr | 131 | 157 | 304 | 600 | 335 | 338 | 0 (0 ms) |
| `settings` | rtl | 197 | 199 | 440 | 916 | 502 | 503 | 0 (0 ms) |

## Weight and layout stability

| screen | dir | requests | decoded | transfer | DOM nodes | CLS |
|---|---|---|---|---|---|---|
| `dashboard` | ltr | 65 | 4,820 KiB | 4,757 KiB | 866 | 0.0095 |
| `dashboard` | rtl | 69 | 5,069 KiB | 5,008 KiB | 866 | 0.0042 |
| `order-list` | ltr | 68 | 4,883 KiB | 4,821 KiB | 823 | 0.0291 |
| `order-list` | rtl | 72 | 5,065 KiB | 5,005 KiB | 823 | 0.028 |
| `product-list` | ltr | 68 | 4,879 KiB | 4,818 KiB | 877 | 0.0594 |
| `product-list` | rtl | 72 | 5,062 KiB | 5,002 KiB | 877 | 0.0555 |
| `customer-list` | ltr | 69 | 4,875 KiB | 4,814 KiB | 683 | 0.0269 |
| `customer-list` | rtl | 73 | 5,053 KiB | 4,993 KiB | 683 | 0.0314 |
| `coupon-list` | ltr | 68 | 4,851 KiB | 4,790 KiB | 603 | 0.0296 |
| `coupon-list` | rtl | 72 | 5,026 KiB | 4,966 KiB | 603 | 0.0297 |
| `settings` | ltr | 60 | 4,728 KiB | 4,664 KiB | 583 | 0.0049 |
| `settings` | rtl | 63 | 4,883 KiB | 4,820 KiB | 583 | 0.0057 |

### CLS against the 0.1 "good" threshold

Every screen in this run is at or under 0.1. The worst is 0.0594.

This paragraph is computed from `baseline.json` at render time. The hand-written version of
this file claimed a screen was inside the threshold while the data file recorded `0.1182`
for it — which is why the claim is now derived and not typed.

