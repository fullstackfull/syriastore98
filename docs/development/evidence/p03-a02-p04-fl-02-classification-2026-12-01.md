# `P03-A-02` and `P04-FL-02` — classified, and an answer to "is the field-maintenance pattern per-section?"

**Date:** 2026-12-01 · **Branch:** `wk/store` · Two phases deliberately, to test whether `P04`'s
matrix section was maintained differently from `P02`, `P03` and `P06`.

## 0. The answer to the section question, first, because it is the reason both rows were read

**`P04` shows the same pattern, but the stale field is a DIFFERENT one — and that is more
informative than a plain yes.**

| row | `Responsible` | `Next action` | `Gap` |
|---|---|---|---|
| the eight earlier instances | **stale** | accurate | varies |
| `P04-FL-02` | **stale** | **accurate** (a pointer, and it points true) | **stale** |

So the pattern is **not** per-section and **not** per-field: what it really is, is that **whichever
field a maintenance pass happens to open is the one that gets revised.** `P04-FL-02`'s `Next action`
is one phrase — *"Covered by `P04-P4-03`."* — which is cheap to keep true, and it is true. Its
`Gap` is a sentence of substance, and it is false. **The field most worth distrusting is the one
carrying the most content, not a particular field name** — which is a worse conclusion than
"`Responsible` is unreliable", because it cannot be fixed by looking at one column.

**And the delegation target is the matrix at its best.** `P04-P4-03` re-measured **all three
clauses** of its own `Gap` line, found every one stale, recorded each with the test that closed it,
and its `Next action` now opens *"Nothing engineering may take."* A row that audits itself is the
counter-example to the pattern, and it is in the same section as `P04-FL-02`.

---

## 1. `P04-FL-02` — the requirement is closed, the `Gap` is stale, and I drove it rather than read it

**Status says `PARTIALLY IMPLEMENTED`; `Responsible` says `Phase 04 engineering`; `Gap` says
*"No from-state transition rules on the shared writer."***

**The shared writer has them.** `Order::order_status_change()` asks
`self::refuseIllegalTransition($order, $order_status)` **before any arm writes**, and returns the
machine's refusal when it answers — and the line above it routes the value through
`FulfilmentStateMachine::wordOf()` first, so the value the machine judges is the value every arm
acts on.

**Driven, not read.** The guard was disarmed in place (`if (false && …)`, one line, no line numbers
moved — the file records four external citations at `:702`, `:709`, `:1064`, `:1453`):

```
22 failed, 11 passed   (OrderFulfilmentStateMachineTest + ApiOrderStatusTransitionTest)
  ⨯ cancel is still refused from every non pending state
  ⨯ a cancelled order cannot be marked delivered
  ⨯ a returned order cannot be marked delivered again
  ⨯ a delivered order cannot be moved back into the in flight states …
  ⨯ premise the web refuses cancel from delivered
  ⨯ a delivered order cannot be cancelled through the admin api
  … 22 in all
```

`Order.php` restored **byte-identical**; both files green again. So the guard is live **and heavily
asserted** — 22 cases depend on it — rather than merely present.

The row's own named tests also pass: `ApiOrderStatusTransitionTest` +
`DeliverySyriaReturnRestockTest` + `FulfilmentStateMachineTest` → **32 passed, 356 assertions**.

**Classification: `Responsible` should not be `Phase 04 engineering`.** Following the pointer,
`P04-P4-03`'s `Next action` reads *"Nothing engineering may take"* — the two remaining clauses are
owner decisions (`H4` for `GAP-255`, and a scope view on whether a courier may declare goods
returned). **So `P04-FL-02` is the owner's, through its delegate, and its `Gap` line should record
that the shared-writer clause closed.** Nothing to build.

---

## 2. `P03-A-02` — one owner item, and one decision whose basis is now measured

`Responsible` — *"owner (visual acceptance) + phase 03"* — is **accurate**, and its `Next action`
has two halves:

**(a) Owner visual acceptance of the Phase 03 storefront captures.** Owner's. `P06-08`'s family note
and the Phase 03 documents agree that **no owner visual acceptance exists for any Phase 03 surface**;
Phase 2.5's 24 surfaces were accepted after thirteen corrections, and nothing comparable has
happened here. Nothing to build.

**(b) "decide whether the harnesses become CI gates or are declared manual-by-design."** This is a
decision, and **engineering can produce its basis**, which is what follows.

### 2.1 The row's CI claim re-measured, and it holds

The `Gap` says a grep of `ci.yml` finds no reference to `storefront-matrix.cjs`,
`platform-site-matrix.cjs`, `verify-a11y-matrix.cjs` *"or any Phase 03 `.cjs` tool"*. Re-measured:
**`.cjs` appears in `.github/workflows/` exactly once, and it is a comment** (about the design
system's own browser harness). **10** Phase 03 `.cjs` harnesses exist and **none** is referenced.

### 2.2 What each harness needs that CI does not have

| harness | playwright | axe-core | a running server |
|---|---|---|---|
| `verify-a11y-matrix.cjs` | yes | **yes** | yes |
| `verify-performance-a11y.cjs` | yes | **yes** | yes |
| `platform-site-a11y.cjs` | yes | **yes** | yes |
| `storefront-matrix.cjs`, `platform-site-{journeys,matrix}.cjs`, `verify-{appearance,contrast,light-mode-unchanged,no-cascade-regression}.cjs` | yes | no | yes |

**And neither tool is a dependency of this repository, measured:**

- `package.json`'s `devDependencies` are the eight Vite/Tailwind entries. **Neither `playwright` nor
  `axe-core` is among them**, and `git ls-files` matches **0** files for either name.
- `playwright` resolves to **`/opt/node-tools/node_modules/playwright`** — *outside the repository
  altogether*, a container-level install.
- `axe-core` is **not installed in this container at all** right now (`node_modules/axe-core` does
  not exist); the documented recipe is `npm install --no-save axe-core@4.10.2`.

**So every Phase 03 browser figure rests on a tool that is not part of this project** — one present
only because this container happens to carry it, and one that has to be fetched per run. A fresh
clone on any other machine reproduces none of it without those two installs, plus the seeded
multi-store fixture, `php artisan serve` on a free port, the two dev symlinks and `APP_DEBUG=false`.

### 2.3 The decision has a precedent, written into `ci.yml` itself

`ci.yml` already answers this question for the equivalent harness one phase earlier, in its own
words:

> **THE BROWSER HALF IS DELIBERATELY NOT HERE.** `docs/design-system/tools/browser-checks.cjs`
> covers focus rings, tab order, RTL geometry and overflow at 7 widths — 66 checks that all passed
> during the handover — but it needs Playwright, Chromium and eight rendered fixtures. **Adding that
> to every run is a dependency and a runtime decision for the owner**, not something to slip into a
> security sprint. **It stays a documented manual run.**

The Phase 03 harnesses are the same class and need **strictly more**: the design-system harness
needs eight rendered fixtures, these need a seeded multi-store database, a live application and
(for three of them) a tool fetched at run time.

**Recommendation, with the decision left where it belongs:** declare the Phase 03 harnesses
**manual-by-design on the `ci.yml` precedent**, and record the two undeclared tools as the reason —
rather than gating them, which would make every CI run depend on a container-level install. **No
`ci.yml` change was made**; the standing instruction on that file is unchanged and this is a basis,
not an edit.

**One thing this does NOT say:** manual-by-design is not "unverified". Nine of the ten harnesses
assert their own premises and refuse rather than reporting a reassuring zero — that is why
`P03-A-03`'s sweep could report 104 axe nodes on surfaces an earlier run had never visited. What
manual-by-design costs is **regeneration**: nothing re-runs them when a token changes, which is the
exact failure the `ci.yml` comment above was written about for the *other* harness.

---

## 3. What was run

```
php artisan test ApiOrderStatusTransitionTest DeliverySyriaReturnRestockTest
                 FulfilmentStateMachineTest                     -> 32 passed (356 assertions)
the shared-writer guard disarmed in place                        -> 22 failed, 11 passed
Order.php restored byte-identical, re-run                        -> green
grep .cjs/playwright/puppeteer/axe over .github/workflows/       -> 1 hit, a comment
per-harness precondition census over the 10 Phase 03 .cjs tools
package.json devDependencies · git ls-files · require.resolve    -> neither tool declared;
                                                                    playwright at /opt/node-tools;
                                                                    axe-core absent
```

**`P04-FL-02`: nothing to build; its `Gap` is stale and its residual is the owner's through
`P04-P4-03`. `P03-A-02`: one owner acceptance, and one decision whose basis is measured above with a
precedent already in `ci.yml`.**
