# Four `IMPLEMENTED — VERIFICATION INCOMPLETE` rows, classified by execution

**Date:** 2026-12-01 · **Branch:** `wk/store` · **Rows:** `P02-XC-05`, `P04-P1-05`, `MARKET-004`,
`SUPPORT-003`

The assignment's first job was to say which of the four are **engineering's**. Each row was read to
its end and what it names was **run**. The answer is that **none of the four needs engineering to
produce evidence**, and the four reasons are different — which is why the question was worth asking
separately of each.

| row | classification | whose |
|---|---|---|
| `P04-P1-05` | **the artefact already exists** — built 2026-12-01 under a DIFFERENT requirement id, so nothing linked it back | nobody — reconcile |
| `P02-XC-05` | **the census it asks for already exists**, and its `Gap` is wrong in three places — but the gap it names is real and NARROWER | nobody — reconcile, then re-scope |
| `SUPPORT-003` | **owner acceptance.** A review requirement is discharged by its verdict being *accepted* | **the owner** |
| `MARKET-004` | **environment.** The prohibition names PRODUCTION and this container is not production | **a deployed host** |

Nothing was promoted: promotion is the coordinator's. Nothing in either stale row was edited —
both are reported here instead, because a lane editing its own evidence into somebody else's row is
how the register's figures drift.

---

## 1. `P04-P1-05` — the artefact exists, under another id

Its `Next action` reads: *"None for the harness — it exists … The remaining gap in this row's own
wording is the **evidence artefact** (a `docs/development/phase-4/evidence/` directory, **which
still does not exist**, where phases 2, 2.5, 3 and 6 each have one); a rendered capture of the same
journey belongs there, not a second harness."*

**Measured: it exists, with the capture, and it is of this journey.**

| | |
|---|---|
| `docs/development/phase-4/evidence/` | **exists** — added at `17a2e64bb`, 2026-12-01 03:12 UTC. All **seven** phase directories now have one (1, 2, 2.5, 3, 4, 5, 6) |
| `journey-2026-12-01/` | **five** PNG captures — `01-product-list`, `02-cart`, `03-checkout`, `04-order-complete`, `05-forged-order-link` — plus `run.txt` |
| what `run.txt` records | the order the run actually wrote, read back out of the database: `product_order_id 020261201084049`, `payment_type cod`, **`is_guest 1`**, `final_price 65`, `user_name Guest`; `orders` 10 → 11 |
| the harness the row names | `tests/Feature/Journeys/CommerceJourneyTest` → **9 passed, 165 assertions** (re-run today) |

**The reason nobody noticed is the interesting part, and it is not that the row is careless.** The
directory was built for **`P04-EV-02`**, and `evidence/README.md` opens by naming that row, not this
one: *"`P04-EV-02` recorded that this directory did not exist…"*. So two rows asked for the same
artefact in different words, one of them got it, and **the row that asked for it in its `Next
action` is the one still saying it does not exist.** This is `GAP-305` habit 1 — a discharged
sentence left standing — arriving by a route habit 1 does not cover: not a stale bullet in the row
that was worked on, but a stale bullet in a row that was *never opened*, because the work was
dispatched against its sibling.

So the reconciliation is cheap and the lesson is not: **`GAP-305`'s habit 3 says to grep for the
artefact a `Next action` asks for before accepting it as work. That grep has to be for the
ARTEFACT, not for the requirement id** — searching `P04-P1-05` finds nothing in the evidence
directory, and searching `docs/development/phase-4/evidence` finds it immediately.

**One thing the capture set adds beyond the requirement**, recorded rather than left to be found:
`05-forged-order-link.png` is not part of a guest purchase at all. It is the refusal of an order
link minted with the application's own encrypter against an order the caller does not own —
**HTTP 403** — i.e. the negative control beside the happy path, and a re-run of a refutation
(`APP_KEY` is in git history, so the link is forgeable and the page is refused anyway) that would
otherwise have decayed into folklore.

---

## 2. `P02-XC-05` — the census exists; the `Gap` is wrong three times; the real gap is narrower

Its `Gap`: *"There is no single global proof that no WorkDo capability was lost; the evidence is a
set of per-screen inventories plus a no-edit guard. CLAUDE.md also records that no WorkDo module
loads in a test run unless the test inserts an `add_on_managers` row, so the suite is structurally
blind to module routes."*
Its `Next action`: *"If a stronger claim is needed before release, **enable the modules in a run and
census their routes** rather than inferring from the no-edit guard."*

**That census was built for `P1-SEC-04` and it is in the suite.** `tests/Support/Security/bin/route-census.php`
boots its own application, loads every package in `packages/workdo/` **through the production
loader** (`PackageServiceProvider::loadAddons`, reached by reflection) and prints one row per
route+verb; `tests/Feature/Security/RouteCensusGateTest` runs it and judges the rows.

**Measured today, by running the census and cross-tabulating its output against the manifest:**

| | |
|---|---|
| census rows | **3,046** route+verb rows — **1,464** module routes, 1,582 host routes |
| packages loaded / contributing routes | **70** loaded, **68** appear in the route table |
| classified in `app/Support/ModuleRouteManifest` | **877** keys — `ADMINISTRATIVE` **634** + `ANONYMOUS_BY_DESIGN` **243** (read **841 = 598 + 243** until 2026-12-17: the total was internally consistent with its own halves and wrong against the constant, which is the failure a sum-only check cannot see) |
| of those 841, now carrying auth middleware | **389** — the guard closed them after classification |
| of those 841, still unauthenticated | **452** — matching the census's own unauthenticated-module-route count exactly |
| classified keys missing from the census | **0** — which is why the gate is green |
| the gate | `RouteCensusGateTest` → **11 passed, 1,530 assertions** |

**Three things in the `Gap` are wrong, and the third is the one that matters.**

1. *"no WorkDo module loads in a test run unless the test inserts an `add_on_managers` row"* — this
   is a restatement of `CLAUDE.md`, and `CLAUDE.md` does not say it. It says **most** modules do,
   and that `LynomiaChat` and `LandingPage` are in `PackageServiceProvider::register()`'s
   `$staticAddons` (`app/Providers/PackageServiceProvider.php`, `$staticAddons = ['LandingPage',
   'LynomiaChat']`), so those two resolve with the table **empty**. A row that restates a
   counter-intuitive fact in stronger words than its source is the same hazard as a duplicated
   figure nothing asserts.
2. *"the suite is structurally blind to module routes"* — that is true of an ordinary Feature test
   and **not** of the suite, which has contained a gate over all 68 modules' routes since
   `P1-SEC-04` (70 packages loaded, 68 of them contributing routes). The census exists *because* of the blindness; the row reads the premise and misses
   the remedy.
3. *"there is no single global proof that no WorkDo capability was lost"* — **and this one I drove
   rather than read**, because a reading would not settle whether the gate detects LOSS or only
   ADDITION. `RouteCensusGateTest::test_every_classification_still_names_a_real_module_route()`
   checks each of the 841 classified keys against the census's module routes, so a route that
   disappears leaves a key with nothing behind it. Mutation: one classification was added for a
   route that does not exist — the state a module is in *after* a capability is removed — and the
   gate failed:

   > `⨯ every classification still names a real module route`
   > `Classified keys that are no longer module routes (remove them; a stale key pre-classifies a
   > future route that reuses it).`

   Two cases failed, 1,532 assertions ran. `ModuleRouteManifest.php` was then restored
   **byte-identical** (`git status` clean) and the gate returns to 11 passed.

**So a global loss detector exists — over 841 of the 1,464 module routes — and the honest figure is
that one, not "global".** The other **623** module routes are ones that already carried
authentication middleware when the census was taken, so no table classifies them and no key goes
stale if they vanish. That is a real residue and the row should say it, because *"no single global
proof"* and *"a loss detector over 841 of 1,464 module routes, chosen by whether they were
unauthenticated in 2026-11"* are different claims and only the second is true.

**And a route census is not a capability census, which is the larger half of what the row wants.**
A route that survives while its handler is gutted, a view that stops rendering a field, a module
whose screen loads and whose button no longer saves — none of that moves the route table. The
per-screen field inventories (product create 45→45, edit 48→48) and the AJAX-popup ratchet cover
part of it; nothing covers all of it. **The accurate statement is: the global ROUTE proof exists for
841 of 1,464 module routes, and a global CAPABILITY proof does not exist and was never attempted.**
Whether the narrower residue blocks release is the release review's call — which is already what
the row's `Responsible` says (*"Phase 2.5 / release review"*), so **nothing here is engineering's
either.**

---

## 3. `SUPPORT-003` — owner acceptance, and there is no engineering action to invent

The row says this itself, in both the places that matter.
`Responsible`: **"owner (accept the verdict); Phase 06 thereafter"**.
`Next action`: *"Put 'keep both desks and fix in place' to the owner as a decision. If it is
accepted, this row is complete on evidence independent of the pairing; if it is not, the replacement
question reopens."*

And its `Gap` (a) states the principle worth keeping: *"a review requirement is discharged by its
**verdict being accepted**, and 'keep both and fix in place' is an engineering conclusion with no
owner decision behind it. Until the owner accepts it, the review exists and its disposition does
not."* Its (d) adds: *"for `SUPPORT-003` acceptance is not a formality, it is the requirement."*

**The review itself was real, not a reading.** `GAP-176` records it **SATISFIED 2026-11-25** with
the verdict KEEP BOTH AND FIX IN PLACE, and **four first-party defects found by the review and
closed in the same change** — the merchant reply door (`SupportTicketController::conversion_store`
resolved tickets with a bare `SupportTicket::find()` and wrote **cross-tenant replies** for a
principal that resolves no tenant, filing the row and its attachment under the *actor's* store); the
shopper ticket list and both order pickers in `AccountProfileController` with no store predicate
from any source; `ticket_id = time()`, which gives two shoppers in one second one number; and a
`$fillable` column that does not exist. A fifth is tracked separately as `GAP-349`.

**The question for the owner is one sentence: accept "keep both desks and fix in place"?** On yes,
the row completes on evidence that already exists. On no, the replacement question reopens and
becomes Phase 06 engineering. **No engineering action is available in between, and I did not invent
one.**

---

## 4. `MARKET-004` — the prohibition names PRODUCTION, and this container is not production

Half of this row is already closed and says so: `Gap` (a) reads **"CLOSED 2026-12-01"**, and the
`Next action` is explicit that it must not be re-opened — *"The three survivors are DISCHARGED — do
not re-run them as open items."* **I did not re-run them.**

What remains is `(b)`, and it is an environment boundary rather than unfinished work. The
requirement is «عدم تنفيذ كود خارجي غير موثوق داخل **الإنتاج**» — *in production* — and the row
states the rule that applies: *"everything above was measured in this container … absence of
evidence here is not evidence of absence there — and it cuts both ways for a control."* **A control
measured only in a container is exactly as unproven in production as a defect measured only in a
container.**

**What would discharge `(b)`, so the owner is deciding about three real reads rather than an
abstraction:**

1. On the **deployed host**, that `App\Support\Modules\ModuleTrust` is the code path that actually
   runs — i.e. that the host is on a build carrying it. This matters because the defect was not a
   missing feature but a missing predicate: `PackageServiceProvider::loadDynamicAddons()` plucked
   `is_enable` **with no `is_enable` predicate** and handed the result to `loadAddons()`, which
   registers every provider the package's own `composer.json` names. The switch gated routes, not
   execution.
2. That `module_review_records` exists on the production database, and that no installed package is
   registered without a row.
3. That no package sits in production's `packages/workdo/` that the trust check does not know about.

All three are **reads**. **None is available from here:** production access is not within this
authorisation, and no production host, credential or connection string belongs in this tree. This is
the same shape as `GAP-392`'s retro-validation limb — an instrument that cannot see a corpus makes
no claim about that corpus, and says so rather than reporting a reassuring zero. The honest
disposition is that `(b)` is a **deployment-time check**, and the right place for it is the release
checklist, not a Phase 06 engineering row.

---

## 5. What was run

```
php artisan test tests/Feature/Journeys/CommerceJourneyTest.php \
                 tests/Feature/Security/RouteCensusGateTest.php   -> 20 passed (1695 assertions)
                                                                     = 9 (165) + 11 (1530)
php tests/Support/Security/bin/route-census.php                   -> exit 0, 3046 rows
  cross-tabulated against ModuleRouteManifest                     -> 841 classified, 0 missing,
                                                                     389 now authenticated,
                                                                     452 still unauthenticated
  the loss-detection mutation (one invented classification)       ->  2 failed (1532 assertions)
  ModuleRouteManifest.php restored byte-identical, re-run         -> 11 passed
```

**Nothing was built, because nothing in these four rows needed building.** Two of the four are
reconciliations — their own text understates what exists — **one is a single owner question**, and
**one is a check that can only be made where the prohibition applies.** The one finding that is not
a reconciliation is `P02-XC-05`'s residue: the loss detector covers **841 of 1,464** module routes
and no capability-level proof exists at all, which is a narrower and more actionable gap than the
row records.
