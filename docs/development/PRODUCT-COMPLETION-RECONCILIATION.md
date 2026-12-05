# Product completion reconciliation — what is actually unbuilt

**Date:** 2026-12-04 · **Branch:** `claude/wizardly-turing-yx6ndm` · **Not authorised to merge or release.**

This answers the owner's instruction of 2026-12-04:

> *"Using the existing Master Product Plan and current implementation evidence, identify the actual
> remaining UNBUILT or INCOMPLETE PRODUCT FUNCTIONALITY across all phases and both repositories.
> For each phase distinguish: functionality already implemented; functionality still requiring
> actual programming; verification-only work; human acceptance and production-only blockers."*

and the A–G reconciliation their earlier item 11 asked for.

**This is not a new master plan, a new register, or a new audit.** It is a reading of
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and `master-plan/DECISION-ID-REGISTER.md` as they already
stand, plus one measurement those two documents do not contain. Nothing here replaces either.
Per the owner's exclusion, **nothing in this document counts as functionality delivered** — the
delivery is in the lanes recorded in §5 and reports by requirement id.

---

## 1. The headline, in two numbers

**The matrix says 8 of its 386 classified rows need actual programming, and 86 are parked waiting
for the owner to decide something.** That is the uncomfortable shape of the project: the thing
blocking completion, by the project's own record, is not unwritten code — it is unanswered
questions.

**But the matrix is measuring the wrong population.** The recovered plan's own
`DECISION-ID-REGISTER.md` carries **114** requirement ids as individual rows with their verbatim
Arabic text. **69 of those 114 have no row in the matrix at all**, so nothing in the 386 says
whether they are built. §3 measures what the codebase says instead: **55 of the 69 already have a
test artefact under their own id**, and **8** are genuinely unaddressed and buildable. **That is where genuinely
unbuilt product functionality lives**, and it is why the previous figure — "200 open of 406" —
could neither be acted on nor believed: it was counting phase-slice bookkeeping rows, not the
owner's requirements.

The ten lanes in §5 are measuring those 69 against source and building what is missing.

---

## 2. A–G reconciliation of the matrix (exact totals, not a sample)

Over the **386** rows carrying a parseable `**Status:**`. (The file has **387** `###` headings; one
of them, `CHAN-001 … CHAN-004`, is a family-level group covering four ids — so 386 rows cover 389
ids. That is a real off-by-one in any count of this file and is stated rather than smoothed.)

| | category | rows |
|---|---|---|
| **A** | implemented **and** verified | **207** |
| **B** | implemented, awaiting verification | **17** |
| **C** | **actual remaining programming** | **8** |
| **D** | human acceptance only | **21** |
| **E** | production or external dependency | **25** |
| **F** | owner-approved deferral or exclusion | **22** |
| **G** | owner decision / genuinely unresolved scope | **86** |
| | total | **386** |

**Method, stated so the number can be challenged.** Each row's `**Status:**` gives the first cut;
the 117 `PARTIALLY IMPLEMENTED` and `NOT IMPLEMENTED` rows were then classified from their
`**Next action:**` and `**Gap:**` text, and the 32 that a keyword pass put in **C** were read by
hand — 24 of them moved. A keyword pass cannot read `DISCHARGED`, which is how six rows whose work
is *finished* were sitting in the candidate-programming bucket. **If this table is wrong, it is
most likely wrong inside G**, which is large enough that some of its 86 rows will be escalations
rather than real decisions — §4 is the part of that already found and acted on.

### Category C in full — the eight rows

| id | what remains |
|---|---|
| `P01-C2` | establish writer by writer whether the printed coupon is the charged coupon (**the same subject as `GAP-1401`** — assigned to lane A) |
| `P01-G4` | blocked on `C1`; re-run after it closes |
| `P01-LEDGER-ORD-09` | implement a scoped expiring document token **after** the owner sets its lifetime |
| `P01-LEDGER-SEC-32` | implement limbs (c) and (d) to `D4`'s specification (the column itself needs `D-15`) |
| `P04-P6-04` | `GAP-261`'s negative-total residual (assigned to lane B) |
| `P05-02` | the five §1–§10 metrics that reach no surface |
| `P05-MKT-ANA` | `ANA-010`'s residual |
| `SUPPORT-001` | the `ticket_id` unique index (assigned to lane J; the three new tables stay the owner's) |

---

## 3. The 69 recovered requirement ids with no matrix row

Measured by comparing every `` | `ID` | `` row of `master-plan/DECISION-ID-REGISTER.md` against every
id named in any `###` heading of the matrix — **including the ids inside a grouped heading**, which
is the check that keeps `CHAN-001`…`CHAN-004` out of this list. The raw difference is **81**; **12**
of those are the `EX-*` exclusions, which are exclusions rather than requirements and correctly have
no row. **69 requirement ids remain.**

**The project has been tracking 20 of these as "recovered but untracked"** (`GAP-182`…`GAP-199`,
`GAP-231`, `GAP-232`). **The real figure is 69**, and the 49 nobody counted are not a long tail:
they include the whole of the pricing engine, the whole of returns and exchange, and nine of the ten
inventory requirements.

Not one of these is a documentation gap: they are product capabilities, in the owner's own words.

| family | ids | subject |
|---|---|---|
| `PRD` | 001, 003, 004, 006 | full product editor; variants and customisations; storing the customisation choice **and its price** in the order; manual and smart collections |
| `INV` | 001–005, 007–010 | default and multi-warehouse; one source for actual/reserved/available; movements and stocktakes; **prevent selling above available by default**; **reserve at order confirmation, not add-to-cart**; warehouse selection and override; split fulfilment; negative stock not sellable; (010 is excluded by `EX-004`) |
| `ORD` | 001–007, 009 | order table and Kanban; fixed stages; **separate order / payment / fulfilment / shipping status**; no product edits after creation; delivery-data edits within permissions; correction by cancellation plus linked replacement; manual orders from phone, chat and POS; a "needs follow-up" centre |
| `PRICE` | 001–007 | **one central pricing engine**; price lists for wholesale, tiers, markets, channels; prices for variants and bundles; explicit discount priority; **never auto-pick the lowest price, never auto-stack discounts**; preview and explain the final price; **server-side final calculation storing the original price detail in the order** |
| `RET` | 001–007 | full and partial returns; **inspect condition before returning to sale**; exchange via a new linked order; price/shipping/payment differences; **no refund beyond entitlement**; **no duplicate refunds or duplicate stock adjustments**; keep the original record |
| `MKT` | 001–010 | independent marketing section; simple by default; coupons, automatic discounts and BOGO; static and dynamic segments; loyalty, VIP and referrals with a transaction log; **reverse rewards on cancellation and refund**; cart and payment recovery without duplication; consent and eligibility; Lynomia when ready; in-store conversion tools |
| `ANA` | 001–010 | the analytics centre; comparisons and saved periods; custom reports, export and scheduling; conversion, device and channel; **separate sales, collection, settlement and profitability**; **do not claim precise profitability when cost or fee data is missing**; show data quality and omissions; document metric definitions; alerts; **do not build a new accounting engine** |
| `IAM` | 001–004 | fine-grained Super Admin permissions; strong authentication and session management; **two-person approval for dangerous actions**; central audit log and incident response |
| `DATA` | 001–010 | isolate store data at every layer; protected backups and **real** restore tests; measured recovery objectives; staging; safe import of products, customers, stock and historical orders; import preview and duplicate detection; **historical orders must not count as new sales**; protect customisations during migration; realistic rollback plans; **prevent re-execution of financial and inventory events** |

**Untracked does not mean unassessed, and the first draft of this section said it did.** That claim
was wrong and is withdrawn. Measured against `git ls-files` and `git grep` over `tests/`:

| | ids |
|---|---|
| have a test artefact naming or citing the id | **55** |
| have **nothing** in `tests/` | **14** |

So the work was dispatched against these requirements all along — under the requirement id, in
`tests/`, where neither the matrix nor a grep of `app/` would ever find it. `INV-005` has
`tests/Unit/Commerce/Inv005ReservationPointTest.php`; `PRICE-002` and `PRICE-004`, `ORD-003`,
`ORD-004`/`ORD-005` and `INV-010` each have a file named after them; `MKT-005` is cited by 21 test
files and has a dedicated mutation harness; `IAM-001`, `IAM-003` and `IAM-004` each have one. A
mutation harness named after an id is the strongest evidence form this project uses — it means the
capability was measured *and* the measurement was proved to catch its subject.

**This is `GAP-305`'s mis-dispatch route one step further out.** Grepping for a requirement id finds
nothing in `app/`, so the id reads as untouched; the artefact is in `tests/` under that same id. Each
lane has now been sent the artefact list for its own ids with instructions to read before building,
because the cost of getting this wrong is a second copy of a capability that already works.

**The fourteen with nothing in `tests/`** are: `ORD-001`, `ORD-002`, `ORD-007`, `ORD-009`,
`PRICE-007`, `MKT-003`, `ANA-010`, `DATA-002`, `DATA-003`, `DATA-004`, `DATA-006`, `DATA-008`,
`DATA-009`, `DATA-010`. Of those, `ANA-010` is a prohibition (*"do NOT build a new accounting
engine"*), and `DATA-002`/`003`/`004`/`008`/`009` need real backups, a measured recovery objective,
a staging environment or a production target — infrastructure this container does not have and the
owner has not authorised, so they are category **E** and not buildable here.

**That leaves eight genuinely unaddressed, buildable original requirements** — the sharpest answer
this reconciliation produces:

| id | requirement | lane |
|---|---|---|
| `ORD-001` | order table, with an optional Kanban view | C |
| `ORD-002` | fixed general order stages | C |
| `ORD-007` | manual orders from phone, chat and point of sale | C |
| `ORD-009` | a "needs follow-up" centre | C |
| `PRICE-007` | server-side final calculation, storing the original price detail in the order | A |
| `MKT-003` | coupons, automatic discounts and **BOGO** | F |
| `DATA-006` | import preview, duplicate detection and a result report | G |
| `DATA-010` | **prevent re-execution of financial and inventory events** | G |

`PRICE-007` is the requirement `S21.4` violates and the one `GAP-1401` is an instance of.
`DATA-010` is the general form of two live money paths whose particular cases lanes B and E own.

Establishing the state of the other 55 **is** the lanes' first act, and it is a source measurement,
not an audit: each lane reports `BUILT` / `ALREADY PRESENT` / `NEEDS AN OWNER DECISION` /
`EXTERNALLY BLOCKED` per id.

**Three texts are still missing** (1 `GOV`, 2 `ARCH`) and are **not** reconstructed here — category
**G** by the owner's definition, and their instruction not to invent them stands.

---

## 4. Four things the matrix parked as decisions that were not decisions

Found while reading the 86 **G** rows. Each is now lane work, because the owner's standing
instruction already answers it and *"do not silently reduce the original scope"* forbids asking
again:

1. **SEO (`P03-MP-01`)** — canonical, `hreflang` ar/en, sitemap, robots, structured data. The row
   said *"raise SEO to the owner as an unaddressed Phase 03 scope item … and assign it to a phase."*
   The approved plan already names Phase 03 as *"themes, visual editor, shopper experience, checkout
   UX, **SEO**"*. Asking whether to build approved scope is reducing it. → **lane D builds it.**
2. **The theme reorder screen has no effect (`P03-B-06`)** — merchants reorder sections, rows are
   written to `ThemeCustomizeOrder`, and no template reads them. The row offered "wire it up **or**
   withdraw the screen". Withdrawing reduces scope. → **lane D wires it up.**
3. **Commerce channels obligations 3 and 5 (`P04-CH-01`)** — the row says in terms that *"engineering
   may proceed on 3 and 5 (conflict detection and isolation) without a new decision"*, and the row
   still reads `NOT IMPLEMENTED`. → **lane J builds them.** Obligations 1 and 2 stay reserved.
4. **Pre-order wiring (`INV-006`)** — the write side is built; the row asks the owner whether to wire
   it. It is approved scope (`GAP-182`, plan §04-B) and it is the explicit *exception* to `INV-004`'s
   default. → **lane C builds both together.**

### And one defect parked as a decision, which the owner should see first

**`P04-P8-02` / work-queue `S21.4`: every taxed order overcharges the shopper.** The matrix records,
as a measurement, that the derivation **applies the merchant's tax band twice** — **267.00 charged
against a correct 245.00** on a 2 × 100.00 basket with 25.00 carriage and one 10% band. It is
correctly reserved (changing it alters what every taxed order is charged, which `CLAUDE.md` §2
reserves to the owner) — but it has been sitting in a "decision" column, and it is a **9% live
overcharge**, not a preference.

Lane A has been told to **prepare the corrected derivation behind a flag that is off by default**, with
one test pinning the current 267.00 and one pinning the corrected 245.00, and to establish how many
order writers are affected. Then the owner's decision is a one-line change over proved arithmetic.
**Nothing about what any order is charged has been changed.**

---

## 5. Per phase, and who is building what

Totals are the §2 categories restricted to each phase's ids. "Needs programming" counts **C** plus
the §3 ids assigned to a lane for that phase.

| phase | A | B | C | D | E | F | G | rows | lanes now building |
|---|---|---|---|---|---|---|---|---|---|
| 01 Foundation | 23 | 3 | 4 | 2 | 17 | 4 | 17 | 70 | — (`E`/`G` dominated: restored-backup and `D-15` conditions) |
| 02 Merchant Experience | 100 | 1 | 0 | 0 | 3 | 3 | 7 | 114 | — (partials carried to 2.5 by `P02-XC-07`) |
| 02.5 Premium UI | 33 | 2 | 0 | 1 | 1 | 9 | 6 | 52 | — |
| **03 Storefront** | 22 | 1 | 0 | 2 | 0 | 0 | 11 | 36 | **D** — SEO, theme reorder |
| **04 Commerce** | 23 | 1 | 1 | 1 | 3 | 2 | 16 | 47 | **A** price engine + `GAP-1401` + `S21.4`; **B** returns/exchange + `H4`/`GAP-255`; **C** inventory + orders; **E** COD evidence + `J410` + TLS; **J** channels |
| **05 Marketing & Analytics** | 2 | 3 | 2 | 3 | 1 | 1 | 16 | 28 | **F** marketing + `GAP-962`; **I** metric-layer isolation |
| **06 SaaS & Super Admin** | 4 | 6 | 1 | 12 | 0 | 1 | 13 | 37 | **G** identity/permissions + data safety + `P01-SEC-13`; **J** support index |
| cross-cutting (`GOV-120`, `GOV-137`) | 0 | 0 | 0 | 0 | 0 | 2 | 0 | 2 | — |
| **total** | **207** | **17** | **8** | **21** | **25** | **22** | **86** | **386** | |

Two things this table says that the §2 total does not, and both matter more than the totals:

- **Phase 05 has 2 rows verified complete out of 28.** It is the least-finished phase by a wide
  margin, and 16 of its 28 are in **G** — its blockers are `D-N32`/`D-N33` (may an order carry the
  identity of the visit that produced it) and `D-N37`, not unwritten code.
- **Phase 06 has 12 rows in D** — a third of the phase is waiting on nothing but the owner looking
  at screens in Arabic and English. That is the cheapest unblocking available anywhere in the
  project.

**Both repositories.** Nine lanes work the Laravel repository, each in its own git worktree under
`/home/user/wt/` on `claude/w11-<name>` (one `php artisan test` process per worktree — the rule that
keeps a suite honest). One lane, **H**, works `StoreSyria_app98`, the shipped admin Flutter app:
`ORD-008`'s fulfilment stages, `P05-08`'s customer-insight change, `P04-FL-02` compatibility, and
the API-compatibility evidence for the merge package — **which is not Laravel's PR chain**, per the
owner's warning. Flutter 3.47.7, a byte-identical lockfile and the 248-info analyzer ceiling are
constraints on that lane, not targets.

Every lane's brief carries the same boundaries: no production execution, no retrospective financial
adjustment, fail-closed settlement preserved, the 14-day grace period preserved, no vendored
`packages/workdo/` edits, the `tenant-authz-reviewer` review mandatory on anything touching
authorization, tenancy, an order, a payment, a refund, a wallet or stock, and **if a capability
already exists, report it rather than build a second copy.**

---

## 6. What is genuinely the owner's, in one line each

Not the 86 — these are the ones that block a lane *now*. Everything else in **G** can wait.

| ref | question |
|---|---|
| `S21.4` | May the double tax application be corrected? (prepared behind a flag; 9% overcharge today) |
| `P04-COD-01` | Create `cod_collection_events` and the collection-recording surface — or state that COD settlement stays unavailable? (lane E is preparing the migration either way) |
| `J170` | What does an authorised warehouse override *mean* once the sale has already sourced the units? |
| `H4` | Does split fulfilment get a `shipments` entity, changing what `orders.delivered_status` means? |
| `D-N32` / `D-N33` | May an order carry the identity of the visit that produced it? (blocks conversion and campaign-revenue attribution; a persistent schema change) |
| `MKT-006` | Which of four reward-reversal remedies? All four change customer-visible loyalty balances |
| `PRD-002` | What are the business types? (inventing a taxonomy would be inventing product) |
| `PRD-005` | What is a flexible bundle, and how is it priced? |
| `D11` | May the 36 tracked test artefacts be removed? (see below) |
| `P04-P6-05` | Are gateway refunds in scope? (building them needs provider credentials) |

**`D11` is answered as far as it can be without the owner.** The conflict is exact: 443 tracked root
uploads, of which **407** are the historical approved merchant baseline (verified equal to the set at
the merge base with `origin/main`) and **36** are **one identical 695-byte generated fixture image
committed 36 times** across four engineering commits on 2026-11-27 and 2026-11-29, named
`cover.jpg`/`one.jpg` under the dev fixture's store id, 18 of them under a doubled `uploads/uploads/2/`
prefix, referenced by nothing but the manifests. The write that produced them is already fixed.

So *"preserve all 443 tracked uploads"* was written on the premise that all 443 are merchant files,
and that premise is refuted for these 36 and no others — **but refuting a premise is not
authorisation to act on it, so nothing was removed.** The baseline and the residue are now separate,
enumerated files whose distinction is asserted (union equals the tree; no overlap; every quarantined
path a copy of the one known blob; **and no baseline path a copy of it**, which is the silent
re-blessing the single manifest was performing). `guard-no-new-root-uploads.sh` is untouched and
still exits 1 naming all 36. The removal is one precondition-checked command and it is the owner's:
`tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply`.

---

## 7. What this document is not

Per the owner: *"Do not count documentation corrections, new census tests, citation guards or
additional gap-register rows as product functionality delivered."* This document is a reading, and
it delivers nothing. The things it deliberately does **not** do:

- it does not create a competing plan or register — it cites the two that exist;
- it does not reconstruct the three missing `GOV`/`ARCH` texts;
- it does not remove, re-scope or defer any original requirement;
- it does not record acceptance, attestation or approval of anything, and no human review,
  security attestation or financial attestation has been obtained at any point;
- it does not treat a prepared migration as an executed one, anywhere.
