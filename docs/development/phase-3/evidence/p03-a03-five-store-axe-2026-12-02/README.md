# `T7` / `P03-A-03` — the first FIVE-STORE axe run, and the residual 8 measured as **0**

**Date:** 2026-12-02 · **Branch:** `claude/wip2-store` · **232 page loads in ONE run, plus a negative control**

`PHASE-03-PERFORMANCE-TARGETS.md` §2.1 recorded T7 at **8** axe nodes and said, in capitals, that
those 8 were **believed closed and deliberately not written down as closed**:

> All 8 are `button.tab-button` on a stylique store, and the 2026-12-01 tab-strip repair changed
> exactly that declaration in all three themes — driven on **techzonix** and **greentic** […]
> stylique's arm is **not re-measured**, because a clean `migrate:fresh --seed` +
> `seed-p2dev.php` + the phase-3 fixture creates no stylique store with a catalogue […]
> **An inference is not a measurement and this target stays FAILING until one exists.**

That was the correct call and the obstacle was real. It is gone: the fixture's store set is
reproducible as of `p03-fixture-store-set-2026-12-01`, and `damascus-textiles` — **stylique, 32
products** — now exists on a clean database. So the measurement exists.

---

## 1. THE RUN — 5 stores, 2 locales, 4 appearance states, 232 loads, ONE run

`1-five-store-matrix-AFTER.txt`. `verify-a11y-matrix.cjs`, axe-core **4.10.2**, tags
`wcag2a/wcag2aa/wcag21a/wcag21aa`, **`APP_DEBUG=false`**, `SS_P3_PORT=8921`, no `SS_P3_STORES`
filter — so the run carries no "NARROWED RUN" banner, which is the first time that has been true
of a Phase 03 axe run.

```
  232 page load(s) over 40 store/locale/appearance combinations
  5 stores x 2 locales x 4 appearance states x 4 fixed routes + /product/{discovered} + /checkout
  every load rendered the appearance and text direction it was asked for

  AXE-CORE, tags wcag2a/wcag2aa/wcag21a/wcag21aa
    no violations of the rules axe can automate.
```

232 = 160 fixed routes + **32** product-detail pages + 40 checkouts. **T7's measured figure is 0.**

**EVERY EARLIER PHASE 03 AXE FIGURE WAS A NARROWED RUN, AND THAT IS WHY THIS ONE MATTERS.** M2's
*"0 over 160 loads"* scanned 4 routes; `P03-A-03`'s 104 → 8 scanned 2 stores; the techzonix/greentic
widening scanned 2 more; `p3fixt-no-theme` was a fifth run on a different day. Until now the claim
"all five stores are clean" could only be made **across two fixtures on two dates**, which the
`P03-A-03` row says in those words. It is now one run.

## 2. THE NEGATIVE CONTROL — because a zero from an instrument that stopped looking is worthless

`2-NEGATIVE-CONTROL-stylique-ink-reverted.txt`. stylique's one repaired declaration was reverted to
`color: var(--primary-color) !important` and `damascus-textiles` re-scanned with
`--rule color-contrast`:

```
  48 page load(s) over 8 store/locale/appearance combinations
  every combination yielded a product detail route to scan

    color-contrast (serious)   4 rows  4 nodes
      stylique/en/light  stylique/en/auto/os-lt  stylique/ar/light  stylique/ar/auto/os-lt
      <button … class="tab-button md:border-b-2 …   [2.64:1 #f8796c on #ffffff]
    BY ROUTE: color-contrast  /product/{slug}=4
```

The instrument still sees the defect, in the same four appearance/locale cells, at the same
**2.64:1**. The stylesheet was restored byte-for-byte afterwards (`git diff themes/` empty).

**AND THE CONTROL EXPLAINS THE 8, WHICH NOTHING HAD.** One stylique store yields **4** nodes — 2
locales × 2 light appearance states, one node each. The published figure of 8 was **two stylique
stores**: `damascus-textiles` and `aleppo-soap` both carry `theme_id = 'stylique'`. So the "8" was
never 8 distinct defects; it was one declaration counted once per light cell per stylique store.
Worth recording, because the same arithmetic makes `techzonix` 4 and `greentic` 4 — the 24 that
`P03-A-03` reports across three themes is 4 + 4 + 8 + 8, not 8 × 3.

## 3. What T7's 0 does NOT cover, named rather than absorbed

- **Product detail was not scanned on `p3fixt-no-theme`** — 8 of 40 combinations, because that
  store has no catalogue and the harness prints *"not a pass, a gap in this run"* under its own
  heading. The other four stores yielded a product route on all 32 of their combinations. **This
  store's catalogue is the PREMIUM lane's**, by coordination, and is deliberately not seeded here.
- **Zero axe violations is not an accessibility pass**, which the harness prints itself: axe
  automates roughly a third of WCAG, and keyboard order, focus management and whether a label
  describes its control still need a person (`P03-D-07`, the owner's).
- **`T8` is untouched by this run** and stays FAILING at 104 — `J15` / `GAP-300`, the owner's.
- **The active tab's 2px border** is WCAG 1.4.11, which axe's `color-contrast` rule does not
  measure. Measured separately and on its own instrument: see the sibling evidence directory for
  2026-12-02.

## 4. Reproducing it

```
# the fixture, all five stores — see evidence/p03-fixture-store-set-2026-12-01/README.md §3
APP_ENV=local php artisan migrate:fresh --seed --force
APP_ENV=local php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local php docs/development/phase-3/tools/seed-storefront-fixture.php

touch storage/installed
PORT=<a port no other worktree is using> docs/development/phase-2.5/tools/serve-dev.sh

SS_AXE_PATH=<your axe-core 4.10.2 axe.min.js> SS_P3_PORT=<yours> \
  node docs/development/phase-3/tools/verify-a11y-matrix.cjs --detail
```

**The port is not a style preference** and neither is `APP_DEBUG=false`: a shared host means 8899
can be another worktree's server, and with the debug bar on a contrast harness measures
`span.phpdebugbar-badge` at 3.89:1. Both are asserted by the harness and printed in its banner.
