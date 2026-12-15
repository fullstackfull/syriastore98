# Phase 03 — M0's three decisions: what was decided, on what basis, and by whom

**`P03-M0-01` · `GAP-182`-adjacent bookkeeping · written 2026-12-01**

## 0. What this file is, and the one thing it deliberately is not

`PHASE-03-EXECUTION-PREP.md` §M0 requires that *"the three decisions above are recorded"*, and says
of them, verbatim:

> **The three decisions on that map are not engineering choices and should be taken before the first
> commit, not during 03-A.**

All three were resolved **during execution, by engineering**. That cannot be undone by a document
written afterwards, and this file does not pretend otherwise.

**SO THIS IS A PROVENANCE RECORD, NOT A DECISION REGISTER.** The difference is the whole point:

- a **decision register** entry says *the owner decided X on date D*, and is authority;
- a **provenance record** entry says *X is what the product does, here is the basis, and here is
  whether anybody with authority ever ruled on it* — and is a question put to the owner.

`CLAUDE.md` §4.1 states the rule this file is written under: *"every deferral grounded in an actual
owner decision; an engineering report deferring something is not one."* The same holds for a
decision. **`P03-M0-01`'s `Next action` asks for exactly this** — *"record all three with their
actual basis, **flagging which were engineering calls the owner has not ruled on**"* — so the
flagging is the deliverable, not a caveat on it.

**No decision id is minted here.** The id sequence is the product's, not a phase's: the register runs
to **`D-42`**, and **`D-43` is already reserved** by Phase 2.5's unrecorded integration decision
(`P02-5-*`, re-checked 2026-12-01 and still absent). So the next free id is `D-44`. An id in
`PHASE-2.5-DECISION-REGISTER.md`'s sequence means *an owner decided this*; writing one for an
engineering call would be the forgery this file exists to avoid.

---

## 1. The three, at a glance

| # | the question, verbatim from §M0 | what the product does | basis | owner ruling |
|---|---|---|---|---|
| 1 | **"Storefront dark mode: in or out?"** | **IN** — built across all three themes | engineering, M2 | **PARTIAL** — one sentence, and it is about the storage shape, not about in-vs-out |
| 2 | **"Does the official website reuse the theme editor's publish machinery?"** | **NO** — fixed, code-owned pages | engineering, M5 §2, measured | **NONE** |
| 3 | **"What indexes the documentation search?"** | **PHP ranking over a cached index built from files in git** | engineering, M6 §2–3, measured | **NONE** |

**One of three has any owner trace at all, and it is the weakest of the three questions.**

---

## 2. Decision 1 — storefront dark mode

**The question (§M0, verbatim):** *"Storefront dark mode: in or out? It does not exist. Either Phase
03 introduces it across three themes, or storefront acceptance is explicitly two combinations rather
than four. Taking this late invalidates every capture made before it."*

**What the product does:** dark mode is **in**, in all three themes, with per-viewer browser storage
scoped to the individual store (`store-syria:storefront:appearance:s<store id>`), a
`[data-ss-theme="dark"]` layer in `public/css/storefront-appearance.css`, and a
`prefers-color-scheme` arm.

**The owner trace, quoted exactly because its scope is the finding:**
`PHASE-03-M2-PREMIUM-STOREFRONTS.md` §1 reads *"Per-viewer browser storage scoped to the individual
store, **as the owner approved**."*

**That sentence approves the STORAGE SHAPE. It does not answer in-or-out.** A reader can take from
it that the owner knew dark mode was being built — which is real evidence and more than decisions 2
and 3 have — but *"per-viewer, per-store rather than a server-side preference"* is a different
question from *"four acceptance combinations rather than two"*, and only the second is §M0's.

**What rests on it, so the owner knows what an overrule would cost.** §M0 says taking this late
*"invalidates every capture made before it"*, and the phase then built its acceptance on four
combinations throughout: the M2 sweep, the keyboard harness (84 pages = 3 themes × 2 locales × 7
surfaces × **2 appearances**), `P03-A-03`'s 16 captures (2 stores × 2 surfaces × 2 locales × **2
appearances**), `P03-E-03`'s 20 editor cells and `P03-B-02`'s shell captures. **If dark mode is out,
roughly half of Phase 03's rendered evidence is out of scope** and the appearance layer becomes dead
code. If it is in — which is what everything built since assumes — the only thing missing is the
sentence saying so.

---

## 3. Decision 2 — does the official website reuse the theme editor's publish machinery?

**The question (§M0, verbatim):** *"Does the official website reuse the theme editor's publish
machinery? If yes, 03-C waits on 03-B and the critical path lengthens materially. If no, they are
independent."* The dependency map adds: *"DECIDE THIS EARLY — it changes the critical path."*

**What the product does:** **no**. M5 ships fixed, first-party, code-owned pages beside `/`, which is
left rendering the vendored module. No block system, no section builder, no second set of
configurable pages.

**The basis, and it is measured rather than preferred** — `PHASE-03-M5-OFFICIAL-WEBSITE.md` §2:

- `composer.json` carries **no** PSR-4 entry for `Workdo\`, so `class_exists('Workdo\LandingPage\Entities\LandingPageSetting')`
  is **false** under a bare autoloader and true only once `loadAddons()` has run. A first-party view
  naming a `Workdo\LandingPage\*` class would therefore be a fatal error wherever the module is off
  — *"which includes every test run that has not inserted an `add_on_managers` row, i.e. all of
  them."*
- the module's routes are almost all behind `['auth','web','xss','setlocate','verified']`: it
  **configures** a page, it does not serve one.
- the `landing-pages/{slug}` alternative would put marketing copy in a database row, so the pages
  *"exist only after somebody runs a seeder **on production**, which M5 is not authorised to do"*,
  and the copy would live where no diff and no test can see it.

**This is the strongest of the three and the one an owner is most likely to simply ratify** — the
reasoning is a measurement, not a preference, and two of the three constraints (the autoloader and
"no production seeding") are not matters of taste.

**What an overrule would cost:** M5's pages would move onto the M3/M4 versioning machinery, 03-C
would gain a dependency on 03-B, and the critical path lengthens — exactly what §M0 predicted. The
work is not wasted, but the publish/rollback surface would have to grow a second content type.

---

## 4. Decision 3 — what indexes the documentation search?

**The question (§M0, verbatim):** *"What indexes the documentation search? Database full-text, a
package, or a hosted service — each has a different dependency, cost and operational story, and
there is nothing to extend."*

**What the product does:** none of the three. The corpus is Markdown files in git
(`resources/docs/<locale>/<NN-category>/<NN-article>.md`); `DocumentationLibrary` discovers them,
the index is built from them and cached, and `DocumentationSearch` normalises and ranks **in PHP**.

**The basis** — `PHASE-03-M6-DOCUMENTATION-CENTRE.md` §2–3: a database-backed centre has content only
after a production seeder; prose in a row cannot be diffed, searched or asserted; a bilingual pair is
two files side by side rather than a column somebody forgets to fill
(`DocumentationLibraryTest::the_two_languages_carry_the_same_articles` *"is only possible because
they are files"*); and a `LIKE` query would be **worse** here, because MySQL's default collation is
accent- and case-insensitive for Latin and *"does nothing at all about Arabic orthography, which is
where the real misses are"*.

**AND THIS ONE DEPARTS FROM AN ALLOWANCE, WHICH IS WORTH SAYING PLAINLY.** M6 §2 records that *"the
brief allows a database-backed search"* and that one is not used. So decision 3 is not merely
unrecorded — engineering chose **outside** the three options the question listed, on a measured
argument, and nobody with authority has looked at it. That is a different and slightly larger ask of
the owner than ratifying a choice from the menu.

**What an overrule would cost:** `DocumentationSearch` is replaced and the Arabic normalisation it
exists for has to be reproduced in whatever replaces it — which is where the measured argument says
the real misses are. The corpus itself, being files, is unaffected.

---

## 5. What is actually being asked of the owner

Three questions, and they are **ratifications**, not fresh designs — the product already behaves one
way in each case, and the engineering is built and evidenced:

1. **Dark mode is in, and storefront acceptance is four combinations rather than two.** Confirm, or
   say it is out and roughly half of Phase 03's rendered evidence leaves scope.
2. **The official site does not reuse the publish machinery.** Confirm, or require reuse and accept
   a longer critical path.
3. **Documentation search ranks in PHP over a file-built cached index, which is outside the three
   options the question offered.** Confirm, or name which of database full-text, a package or a
   hosted service to adopt.

**On a "yes" to all three**, `D-44`…`D-46` can be minted in the product's sequence (after `D-43`,
which is reserved and still unwritten) and `P03-M0-01` closes on evidence that already exists. **On
any "no"**, the overrule costs are above, each with the work it reopens.

---

## 6. Why `P03-M0-01` cannot be closed by engineering, however this file is written

The requirement is *"the three decisions above are recorded"* about decisions the plan says *"are not
engineering choices"* and *"should be taken before the first commit"*. Both halves matter:

- **the TIMING cannot be retrofitted.** They were taken during execution, and a 2026-12-01 document
  cannot make that 2026-11-12.
- **the AUTHORITY cannot be supplied by this file.** Writing "decided: in" next to decision 1 would
  make this file the authority for a decision its author had no standing to take, which is exactly
  the failure mode `CLAUDE.md` §4.1 names.

So the honest disposition is: **the record now exists and the ruling does not.** The register
`P03-M0-01` asks for is open — this is it — and what remains on the row is an owner ratification,
which makes it an owner item rather than a phase-03 engineering item. The row's `Responsible` reads
`phase 03 (unclosed)`; on the evidence here it is **`owner (ratify all three); phase 03 only if one
is overruled`**, and that correction belongs to whoever maintains the matrix.
