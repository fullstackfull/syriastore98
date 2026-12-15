---
title: "The cited-application-method gate read 2% of its corpus — triage of what it could not see"
date: 2026-12-02
gate: tests/Unit/Governance/CitedMethodsExistTest.php
instrument: the gate's own private detector, driven over a recursive corpus through reflection
---

# 1. The defect in the instrument

`CitedMethodsExistTest` exists to catch a documentary citation that names an **application** method
which does not exist. Its documentary corpus was one `glob()` pattern, `docs/development/*.md`.

**`glob()` is not recursive.** Measured 2026-12-02 on `bcef0b2ec`:

| | |
|---|---|
| files that pattern matches | **10** |
| `*.md` files under `docs/` | **506** |
| share of its own subject the gate read, by file | **2.0 %** |
| citations in all of `docs/` | **4,600** |
| citations the narrow pattern reached | **963** (20.9 %) |

Everything under `phase-1/`, `phase-2/`, `phase-2.5/`, `phase-4/`, `phase-5/`, `phase-6/`,
`security/`, `discovery/`, `design-system/`, `lynomia-integration/`, `integrations/` and `finance/`
was invisible. `CORPUS_DIRS` has always been recursive over `app/`, `tests/`, `routes/`,
`database/` and `config/`, so the blind spot was documentary only — and the documents are where the
project's own convention says a citation lives.

**The gate's docblock had a REASON for the narrowing, and it is the reason this triage exists.** It
said that extending to all of `docs/` adds citations which are *"a dated record of code that WAS
there"*, and that *"re-wording a dated report to satisfy a census would falsify the record."* That
premise is sound and the conclusion drawn from it was not, because the gate's **own second remedy**
answers it exactly: *"Write the absence AS an absence, outside the citation shape: name the class
and the method separately."* Splitting `Class::method()` into a class and a method written apart
changes no word's meaning and falsifies nothing — it removes a false signal of greppability from a
sentence that is true. A past-tense sentence written in the present-tense citation shape is itself
the defect this gate opens by describing: a reader greps, finds nothing, and cannot tell whether
the method moved, was renamed, was deleted, or never existed.

# 2. Re-measurement — method, and the instrument checked before any finding was believed

Measured by driving the gate's **own private `unsatisfiedCitations()` and `corpusShortNameMeanings()`**
over a recursive `docs/**/*.md` corpus through reflection. No second scanner: a second copy of a
regex or a brace walk is the hazard `CLAUDE.md` §3 records (85 methods truncated, 157,827 characters
never scanned). `CITATION` and `CORPUS_DOCS` were read from the class, not restated.

| | |
|---|---|
| newly visible files read | **496** |
| citations in them | **3,637** |
| **findings** | **28** |
| documents carrying them | **18** |
| distinct class-and-method pairs | **10** |

**The reported figure was 28 and this run reads 28**, on `bcef0b2ec`. The figure is quoted with its
commit and is restated nowhere a test does not check it.

**Both of the resolver's null paths were checked, because they are opposite facts.** This gate skips
a citation when its short name resolves to **zero** declared classes *and* when it resolves to
**two or more** (`count($sameName) === 1`); either way the citation is silently `continue`d. So the
instrument's failure direction here is a **false negative**, not a false blame — a short name two
classes declare is never reported. Every one of the 10 absent method names was then grepped for a
`function <name>` declaration across `app/`, `tests/`, `database/`, `routes/`, `config/` and
`packages/`, and the result moved two findings:

* **`switchTo` is declared — as a private test helper**, `OperatorStoreSwitchIsAuditedTest`'s, which
  performs the switch rather than authorising it. Not an alternative for the cited class (the
  suppression step compares classes of the same **short name**), so the finding stands; but a reader
  greping the bare method name finds a hit and would have concluded the citation was fine.
* **`getcard` is declared, on a DIFFERENT `StoreController`** — the vendored Marketing module's, at
  `packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php:338`. Three findings are
  that one method. **The suppression step should have caught it and structurally cannot**, which is
  a real hole in the instrument: `universeClassesNamed()` builds the candidate's FQN from the
  namespace in the file and then gates it on `isResolvable()`, i.e. `class_exists()`. The module's
  namespace is `Workdo\Marketing\app\Http\Controllers` and **it does not autoload in the test
  environment** (measured: `class_exists()` false for both the real spelling and the
  `app`-less one), so every `packages/workdo/` candidate is dropped and the whole suppression
  step is dead for vendored classes. Here it failed in the lucky direction — the citation really
  does name the wrong class, which is a defect `CLAUDE.md` §1 already records as *"a vendored
  module's controller cited as the host's"* — but it could as easily have blamed a correct one.

# 3. The three buckets

| bucket | sites | what it means |
|---|---|---|
| **(a)** the citation names the wrong class; the claim is true | **3** | re-pointed to the class that really has the method |
| **(b)** the method never existed under that name, or existed and is gone | **22** | the sentence is sound, the citation shape is not — taken out of the shape |
| **(c)** **the claim is false** | **3** | the document asserts something the code does not do — §5, reported in full and NOT quietly re-pointed |

# 4. Buckets (a) and (b) — what was repaired, and how

Class and method are written **apart** in every table below on purpose: joined by `::` each row
would itself be a citation of a method that does not exist, and the gate this document reports on
would report this document. That trap has fired eight times on this project and once inside this
gate's own docblock.

## 4.1 Bucket (a) — three sites, one method, the wrong class

| document | class cited | method | the class that has it |
|---|---|---|---|
| `security/J43-DISPOSITION-M-CONTAINMENT` ×2 | `StoreController` | `getcard` | the Marketing module's `StoreController` |
| `security/P01-SECURITY-WORK-QUEUE` | `StoreController` | `getcard` | the same |

Repaired to the fully-qualified vendored spelling, which is **the project's own existing
precedent** — `VendoredModuleRawPrintContainmentTest` already writes it that way in a docblock, and
the gate resolves such a name to nothing and skips it, so the citation is unambiguous to a reader
and silent to the census. Both documents are about that module's card view; the claim (the public
`GET cards/{slug}` route resolving with no authentication middleware) is **true and untouched**.

## 4.2 Bucket (b) — 22 sites

**Twelve are the deleted customer-creation twin.** `Api\DashboardController`'s `store` was removed
on 2026-11-07 under an owner instruction quoted in the work queue; the work queue's own S59 heading
says *"the method is deleted"*. The twelve sites are dated reports, two Arabic owner reports, a
ledger correction, two P25 findings documents and the closure record itself. Every one is a true
statement about code that was there. Shape only.

**Five are the deleted private containment helper.** `ProductController`'s `isInsideUploadsRoot`
existed, and P1-INV-09 deleted it when `StoredUpload` became the single control (`c429c100`). The
five sites are an acceptance criterion quoted in a ledger, a dated read-only audit, and a final
decision report. Shape only — and `AdminApiSettingsSecretsTest` and `MerchantProductOwnershipTest`
already write the same absence outside the citation shape, so the repair matches a live precedent.
(The sixth site is bucket (c); see §5.1.)

| the other five | class cited | method | disposition |
|---|---|---|---|
| `phase-1/02-P0-SECURITY-REVALIDATION` | `StorePolicy` | `switchTo` | a **proposal** — *"Longer term the membership test belongs in a …"*. It never landed; the policy declares only `administerIdentity`. Out of the citation shape. A specification is a different speech act, which the detector cannot distinguish and must not try to |
| `phase-2/E14-GATEWAY-MATRIX-2026-10-31` | `GatewayReplayGuardCensusTest` | `orderWritingControllers` | a **composed name** — no such method, ever (`git log -S` over `app/` and `tests/`: zero). The claim, that an unbounded regex matched the substring inside `PlanOrder::create(`, is true and is recorded verbatim in `OrderWriteCensus`'s own docblock, which replaced that scanner. **NOT re-pointed to the successor** — see the rejected near miss, §6 |
| `phase-2/PHASE-02-TASK-LEDGER` (F98) | `CustomerDataTable` | `rawColumns` | a call the class **makes**, on yajra's builder, not a method it **has**. The claim is true. Repaired to the wording the table's own in-file comment already uses: *this table's `rawColumns()` list* |
| `phase-6/PHASE-06-AUDIT-ATTRIBUTION` | `ThemeVersionController` | `create` | a **composed name** — the Eloquent insert in that controller is `AuditLog::create()`, the only `::create(` in the file. Named as what it is; a model's static `create` is out of the gate's scope by design and is a correct citation |
| `phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS` | `StoreController` | `switchStore` | **never existed** (`git log -S "function switchStore"` over `app/`: zero), but the claim — that the method writing `operator_store_switched` is in that controller — is **true**, and the live method is unambiguous: `changeStore`, which calls `AuditLog::record('operator_store_switched', …)` behind `UserPolicy::isOperator()`. Re-pointed |

**And that last name had rotted into `app/` itself, where no gate could see it.** Three first-party
comments name the same non-existent method — `SupportAccessGate` (in the `Class::method` shape but
without parentheses, which `self::CITATION` requires) and two docblocks inside `StoreController`
itself, three and twenty-three lines above the method they are describing. All three are corrected
to `changeStore` in this change. None was reachable by either citation gate: one lacks the
parentheses, two lack the class. **The paren-less, class-less spelling is a third shape, and
nothing asserts it.**

# 5. Bucket (c) — three sites where the document asserts the opposite of the code

Reported in full, quoted, with the measurement. **The citation is taken out of the shape and the
claim is corrected or flagged in place; neither is quietly re-pointed**, because a correct citation
under a false sentence sends the reader to real code that disagrees with the words beside it, which
is worse than the stale name.

## 5.1 `security/P01-SECURITY-WORK-QUEUE` S38-2 — a row marked OPEN for a defect that is closed

**What the document says** (section heading and body, verbatim):

> ### S38-2 — stored media paths are expanded as GLOB PATTERNS and every match is unlinked
>
> **OPEN, containment missing, reachability latent.** […]
>
> `Utility::changeproductStorageLimit` (`app/Models/Utility.php:857-886`) does not treat a stored
> path as a path
>
> […] the fix is cheap: `ProductController`'s `isInsideUploadsRoot()` [joined by `::` in the
> original] already exists from P1-INV-07
> and wants promoting to a shared helper that both `productImageDelete` and
> `changeproductStorageLimit` call.

**What the code says**, measured 2026-12-02 on `bcef0b2ec`:

* `Utility`'s `changeproductStorageLimit` resolves through `StoredUpload::resolveAll()` as its
  first act, with an in-line note naming the defect it closes. The `File::glob($pattern)` the row
  quotes is **gone**; so is the line range it cites. (Cited by method, not line, deliberately: the
  repair in that row does the same, so it cannot rot the way the range it replaces did.)
* `ProductController`'s `isInsideUploadsRoot` **does not exist**. `grep -rn "function
  isInsideUploadsRoot" app/` returns nothing. The promotion did not happen the way the row
  proposes: a new shared service was written and the private helper was deleted.
* `Product::productImageDelete` goes through `StoredUpload::delete` and `resolveAll`.
* `phase-1/12-PHASE-01-TASK-LEDGER` records the row as **CLOSED 2026-10-23 by `c429c100`**, with
  six mutants and 110 passing tests across two suites.

So the canonical open-security-findings document — the one `CLAUDE.md` §5 points a new reader at —
carries a closed S2-adjacent row as **OPEN**, with a remediation that names a method the same
closure deleted. **The status label is a disposition this lane does not own and is NOT changed
here**: flipping a row in the open-findings list is the integrator's or the owner's call, and this
lane was told not to touch dispositions. The citation is taken out of the shape and a dated,
measured correction is written beside the claim.

## 5.2 and 5.3 `phase-2/PHASE-02-TASK-LEDGER` and `phase-2/PHASE-02-TEST-EVIDENCE` — a deleted fallback described as live, and it is a money-schema claim

**What the documents say** (both, near-identically):

> […] and `SecurityTestCase`'s `requireCurrencyRatesStandIn()` [joined by `::` in the original]
> supplies the **test-local minimum** the
> two existing tests that face this already use (`WebSettingsSecretsTest::setUp`,
> `ChatgptKeyDisclosureTest`) — one shape in the suite rather than three. This is **not** inventing
> the production schema, which `GateFSchemaContainmentTest` forbids […]

**What the code says.** The method was **renamed on 2026-11-02 and its behaviour was deleted, not
moved.** `SecurityTestCase`'s own docblock, above `assertCurrencyRatesIsMigrated()`:

> ASSERT THAT GATE F'S MIGRATION IS PRESENT. **It does not create anything**, and the name says so
> since 2026-11-02 (it was `requireCurrencyRatesStandIn`).
>
> WHAT USED TO BE HERE, AND WHY ITS REMOVAL IS THE POINT. This method **built the table itself**,
> behind `if (! Schema::hasTable(...))`, because the table was declared by no migration. That
> fallback is **DELETED** rather than left dead. It was a loaded gun: it declared COLUMNS ONLY,
> with none of production's unique keys or foreign keys, so if the real migration were ever
> reverted or renamed this suite would have gone GREEN against a **fabricated money schema** — the
> exact failure GATE F exists to prevent.

The live method's body is a single `assertTrue(Schema::hasTable('currency_rates'), …)` whose message
says *"Do NOT answer this by creating the table here"*.

**So the sentence is false in the direction that matters.** It asserts that a stand-in is supplied,
and defends that as *not* inventing the production schema — and GATE F wave 5 removed it precisely
**because** it did invent one. Re-pointing the citation to `assertCurrencyRatesIsMigrated()` would
have produced a passing, greppable, checkable citation under a sentence the code contradicts: the
worst shape this project records. Both sites are corrected at the claim, dated, with the rename and
the deletion named.

# 6. The near miss that was REJECTED, and why rejecting it was the judgement

`phase-2/E14-GATEWAY-MATRIX-2026-10-31` describes *"the unbounded regex in \<that census test's
composed method name\>"* and the scanner it describes really did exist and really did have that
defect — `OrderWriteCensus`'s docblock quotes the old `preg_match` and explains that
`Order::create\s*\(` *"HAS NO LEFT ANCHOR, so it matches the substring inside `PlanOrder::create(`"*.
The live successor is that class's `customerOrderSites()`, and it is **plausible, real, passing and
greppable**.

It is not the same claim. The document's sentence is about the **unbounded** regex; the successor's
entire reason for existing is that it is **not** that regex. Re-pointing would have attached an
"unbounded regex" claim to a method whose docblock refutes it — a checkable citation of the wrong
thing, which reads as verified. The composed name is taken out of the citation shape and the live
locus is named as a separate statement instead, so the reader gains the successor without inheriting
a false attribution.

# 7. The one site that could not be repaired as text, and what was done instead

`security/P01-SECURITY-WORK-QUEUE`'s S59 quotes the **owner's authorising instruction verbatim**,
and the quoted words contain the citation:

> **REMOVED under the owner's instruction of 2026-11-07:** *"You may remove the unconnected
> `DashboardController`'s `store()` [joined by `::` in the original] handler only after proving
> that it has no active routes, dynamic
> callers, internal dependencies or required functionality. Do not create a route to it."*

Three devices were considered and two rejected.

* **Teaching the detector to skip a blockquote: REJECTED.** A `>` marker in these documents carries
  the document's own prose as often as somebody else's words — S59's very next line, inside the same
  blockquote, is the author's *"How it was proven"* evidence. A quotation marker is a
  dangerous-spellings list wearing a safe-set costume, which `CLAUDE.md` §3 records failing twice,
  and it would blind the gate to a large volume of first-party assertion.
* **A marked editorial substitution in square brackets: REJECTED, on reflection, as too heavy.** It
  is the standard device, but it *replaces words* with editorial text.
* **A purely typographic split of the code span: DONE.** The class and the method are written in two
  adjacent code spans instead of one. **Not a single word, and not a single character of the owner's
  prose, is changed** — only the boundary of a Markdown code span, which was the document's own
  typographic addition in the first place. It is strictly the least invasive option available, and it
  is exactly what the gate's second remedy asks for: *name the class and the method separately.* The
  same split is used, for the same reason, in the Arabic translation of that instruction in
  `phase-2.5/PHASE-2.5-REPORT-AR-2026-11-07c`, with **no Arabic editorial prose added** — writing a
  bracketed note into a translated owner quotation is a bigger intervention than the split it would
  explain.

# 8. What was NOT done, and why

* **No exemption entry was added anywhere.** This gate has no declared-stale list at all, and one
  was not created. Widening a corpus into an exemption list would be the gate's own docblock
  violated by the change that widened it.
* **No disposition, status, requirement row or counter was changed.** §5.1's `OPEN` label stands,
  flagged and measured, for its owner.
* **Nothing in `.github/known-test-outcomes.json` was touched.**
* **No vendored file under `packages/workdo/` was touched.**
* **Two pre-existing claims ABOUT this gate were found false and are left for their owners.**
  `MASTER-PLAN-REQUIREMENT-TRACEABILITY` line 542 says this gate *"resolves short names against
  `app/` only"* — already false before this change, since `tests/` and `database/` were added to the
  declared universe on 2026-12-01 — and it is in the matrix the integrator owns.
  `phase-6/PHASE-06-CONTEXTUAL-HELP-AND-ANNOUNCEMENTS` item 4 says a branch's citations *"become
  checked at integration"* on a `class_exists()` basis, which is still true.

# 9. The widening, the floors, and the both-direction mutation proof

## 9.1 What changed in the gate

`CORPUS_DOCS` is now `docs`, walked recursively by the **same single** `filesIn($dir, $extension)`
the PHP half has always used — one walk, not two, because the documentary half being non-recursive
while the source half always was *is* the defect. Measured after the widening: **3,270 corpus
files** (2,763 PHP + 507 Markdown), **2,223 classes in scope**, **7,701 citations verified**,
**0 findings**, 7 tests / 49 assertions, **no declared-stale list created** — this gate has never
had one.

## 9.2 The floors were the reason this passed, and all three had rotted

A floor is only a collapse detector relative to what the corpus should hold.

| floor | set at | % of the first measurement | % of the re-measurement | now |
|---|---|---|---|---|
| corpus files | 1800 | 79 % of 2,271 | **55 %** of 3,270 | **2600** |
| classes in scope | 450 | 82 % of 549 | **20 %** of 2,223 | **1800** |
| citations verified | 3000 | 80 % of 3,755 | **39 %** of 7,701 | **6100** |

At 39 % the documentary half could have fallen back to **ten files** and the premise would still
have passed — the detector meant to catch this defect could not have. The 450 had nothing to do
with the widening: the declared universe gained `tests/` and `database/` on 2026-12-01 and **no
floor moved with it**, which is the same shape as a duplicated figure nothing checks.

**And a volume floor cannot see this defect at all**, so the SHAPE is asserted separately:
`MIN_NESTED_CORPUS_DOCS = 300` against a measured **502** of 507 nested (413 deeper still). A
one-level pattern may match any number of files and still match **zero** inside a subdirectory.

**That premise was WRONG IN ITS FIRST DRAFT, and the mutation proof is what found it.** It measured
depth from the **repository** root, so a corpus narrowed to `docs/development` left that folder's
own top-level files two separators deep and they read as *"nested"* — the shape assertion silently
collapsing back into a second volume floor for exactly the narrowing it exists to refuse. It still
went red, on the count, so an exit code alone would have banked a passing proof of the wrong
property. Depth is now measured from the **corpus** root, where the same narrowing reports **0 of
10**.

## 9.3 The proof, in both directions

Target: `phase-4/P04-P9-01-REACHABILITY-AND-JOURNEYS`, a newly-visible document, at its citation of
`ProductStockService::mustNotOversell()` — which is real, and therefore green today.

| # | mutation | expected | measured |
|---|---|---|---|
| M1 | the cited method renamed in that document (to `ProductStockService`'s `mustNotOversellQuantity`, which does not exist) | RED, naming it | **RED.** 1 failed / 6 passed, printing `P04-P9-01-REACHABILITY-AND-JOURNEYS.md:381`, the citation, and *"App\Services\ProductStockService has no …"* |
| M2 | the same mutation, with the corpus narrowed back to one level and the floors neutralised | GREEN — the defect on demand | **GREEN.** 7 passed |
| M3 | the narrowing alone, document un-mutated, real floors and shape premise intact | RED on the premises | **RED.** 2 failed: *"only **0** of the 10 documentary corpus files lie in a SUBDIRECTORY of docs/development/, against a floor of 300"* and *"only 5,993 citations were verified"* |
| M4 | two lines inserted above every citation in that document (the cited one moves 381 → 383) | GREEN — the key is the method, not the line | **GREEN.** 7 passed |

**M3 carries one result worth keeping: `MIN_CORPUS_FILES` did NOT fire.** The narrowed corpus still
held 2,773 files (2,763 PHP + 10 Markdown), above even the raised floor of 2,600. So the file count
cannot detect a documentary collapse at all while the source half is intact — the shape premise and
the verified-citation floor are the two that do, and that is the argument for having added the
first.

## 9.4 One pre-existing red found en route, and it is not this lane's

`tests/Feature/Tenancy/RawQueryTenancyInventoryTest` fails **2** cases at this branch's base
`bcef0b2ec`, before any change here: `app` raw entry points **287 → 288** and `product_variants`
no-`store_id` **2 → 3**. Attributed: `WarehouseController`'s raw `product_variants` read, added
`2026-12-01` by `9ffd20226` (*P04-P4-02 gap (c)*). All three raw sites are present in
`git show bcef0b2ec:` of their files, this lane's entire `app/` diff is **three comment words**
(a method name and two directions), and the census reads the security work queue only in comments,
by section name. Reported for the integrator. `CLAUDE.md` §3 already records why this one goes
unattributed: *"`tests/Feature/Tenancy` is in no lane's per-slice set."*

Everything else affected ran clean: 45 test files naming any file this lane changed, plus the whole
of `tests/Unit/Governance` — **837 passed, 13,610 assertions**, those 2 pre-existing failures the
only red.
