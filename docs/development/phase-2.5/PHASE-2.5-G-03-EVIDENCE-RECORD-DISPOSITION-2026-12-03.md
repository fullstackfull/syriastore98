# `P2.5-G-03` — the disposition: satisfied going forward, with an enumerated historical exemption

**Written** 2026-12-03 on `claude/w9-l5-evid` at `b0a8e888c`, against the dispatch in
[`../IMPLEMENTATION-BACKLOG-2026-12-02.md`](../IMPLEMENTATION-BACKLOG-2026-12-02.md) bucket 2 item
**#8**: *"Record the disposition the row's engineering already earned."*

**What this document is.** The disposition `P2.5-G-03`'s own `Next action` asks the phase for, and
nothing else. It records no new engineering, re-runs no harness, and produces no evidence: the row
says in terms that there is **"none for the measurement, and none available for the 85"**. Every
figure below was executed for this document and is attributed to the command that produced it.

**What this document is NOT.** It is not an owner decision, it does not claim to be one, and it
does not need one — see §2. It does not promote the row's status label — see §6. It does not add a
second ratchet; the one that exists is the enumeration, and §4 says why copying its list here would
be the hazard rather than the record.

---

## 1. The disposition

> **The requirement is SATISFIED GOING FORWARD, with an ENUMERATED HISTORICAL EXEMPTION.**
>
> Going forward is an **assertion, not an intention**: within
> `docs/development/phase-2.5/evidence/`, no directory can be added that under-records or that
> ships without a machine-readable record, because
> `tests/Unit/Ui/EvidenceDirectoriesRecordWhatTheyVouchForTest` asserts the offender set in **both**
> directions — a new offender fails it, and a declared one that gets fixed fails it too, so the
> exemption cannot outlive its reason.
>
> The exemption is **closed and named**, never "historical directories" as a class. It covers
> exactly the **85** directories that test declares, plus the **29** measured outside its root and
> enumerated in §5. It is **permanent**, because the renders those directories vouch for no longer
> exist; it is **not a deferral**, because nothing is owed.

This is the second of the two shapes the row offers, which is the one its engineering recommends.
The first — *"is `PARTIALLY IMPLEMENTED` the right label"* — is answered separately in §6, because
the row's question conflates two things that have different answers.

---

## 2. Authority: why this is the phase's, and why `CLAUDE.md` §4.1 is not engaged

`CLAUDE.md` §4.1 is unambiguous: *"every deferral grounded in an actual owner decision; an
engineering report deferring something is not one."* That rule is the reason this section exists
rather than being assumed.

**It is not engaged, because nothing here is deferred.** A deferral postpones work that could be
done. The 114 directories' records cannot be produced at any time, by anyone, at any cost: a
`measurements.json` is written **by the run that takes the captures**, and the pages those captures
were taken from are gone. Re-running the harnesses today would describe **different renders** — which
is precisely why the known directory's own record was deliberately left alone rather than
overwritten (`P2.5-G-03`'s `Gap`). So this records an impossibility that has been measured, not a
decision to do something later. There is no future date on which it becomes possible, and therefore
nothing for an owner to authorise or schedule.

**And the row assigns it.** `Responsible: phase`. Its `Next action` says *"The disposition is the
phase's"*. Two independent passes on 2026-12-01 — the measuring one and the re-running one from a
separate worktree — each say the same, and the second changed nothing about it. No owner decision is
cited against this requirement in any of its fields, and none is created by this document.

**What would have needed the owner, and is not done here:** weakening or narrowing the ratchet,
deleting any existing evidence, overwriting a historical `measurements.json` with today's
measurements, or recording the requirement as waived. None of those happens below.

---

## 3. The measurement, executed for this document

Instrument: `tests/Support/bin/census-evidence-record-completeness.php` — read-only, standalone PHP,
no framework. Run from the repository root on 2026-12-03 at `b0a8e888c`, under
`/proc/loadavg` **2.14** against `nproc` **4**.

```
$ php tests/Support/bin/census-evidence-record-completeness.php
EVIDENCE DIRECTORIES HOLDING CAPTURES: 94

  record covers every surface .......... 9
  record UNDER-RECORDS ................. 4
  NO machine-readable record at all .... 81
  record present but unreadable ........ 0

UNDER-RECORDING -- vouches for more surfaces than its own record holds:
  web-closure-frag-2026-11-10              vouches for  29, records   1
  web-components-2026-11-10                vouches for  10, records   2
  web-fragments-2026-11-10                 vouches for   8, records   2
  web-modals2-2026-11-10                   vouches for   3, records   2
```

**This reproduces the row's figures exactly** — 94 / 9 / 4 / 81 / 0, with the same four
under-recorders and the same two numerators — which is the third independent run of this census and
the second from a separate worktree. `unreadable` is **0**, so no directory is being counted as
zero because the reader cannot parse its shape, which is the trap the census documents against
itself.

The nine that satisfy the requirement, for the record, since this is the set the disposition says is
evidenced: `frag-unfiltered-2026-12-01`, `h04-premium-before-after-2026-12-01`, `pkg-b`,
`pkg-j-confirm-dialog`, `pkg-l-customer-timeline`, `web-closure-2026-11-10`,
`web-modals-2026-11-10`, `web-row-actions-2026-11-10`, `web-settings-tabs-2026-11-09`.

---

## 4. The exemption is enumerated by the ratchet, and is deliberately not copied here

`EvidenceDirectoriesRecordWhatTheyVouchForTest` declares the exemption as two named lists:
`UNDER_RECORDING` and `NO_RECORD`. Counted from the file for this document: **4 + 81 = 85**, which
is the figure the row uses.

**Both directions were computed against today's census, directly from those two constants:**

```
declared UNDER_RECORDING=4  NO_RECORD=81  total declared=85
newUnder=[]  newNone=[]  fixedUnder=[]  fixedNone=[]
```

So no directory under-records or lacks a record that is not declared (`newUnder`, `newNone`), and no
declared directory has since been fixed while staying declared (`fixedUnder`, `fixedNone`). That is
the whole of what the test asserts, reproduced arithmetically because PHPUnit could not be executed
in this container — §7 states that limitation precisely rather than leaving it to be assumed.

**The 85 names are NOT reproduced in this document, and that is the record working rather than a
gap in it.** `CLAUDE.md` records the hazard in one line — *"a duplicated figure is only safe if
something checks it"* — and a second copy of an exemption list is the worst case of it: the
`mutate-p25-f03-g03-ratchets.py` harness already carries a mutant for *"a directory that has a
record is declared as having none (a stale exemption)"*, and that mutant is caught **because the
list lives in one place that the census is compared against**. A prose copy would be checked by
nothing, would go stale the first time a directory was fixed, and would then be the authority a
reader quotes. The enumeration is the test; this document points at it.

**The four under-recorders are named here** because they are the different case — they hold a
record that is *short*, not absent, and their numerators are the measurement:
`web-closure-frag-2026-11-10` (29 vouched, 1 recorded), `web-components-2026-11-10` (10, 2),
`web-fragments-2026-11-10` (8, 2), `web-modals2-2026-11-10` (3, 2).

---

## 5. The 29 outside the ratchet's root, enumerated here because nothing else enumerates them

`P2.5-G-03` is a requirement about evidence directories, not about Phase 2.5's. The census's default
root is `docs/development/phase-2.5/evidence` and the row is explicit that it must stay that way:
widening it would silently redefine the ratchet's subject. So the other phases' trees were measured
with `--root` and are enumerated here, by name, since no test and no other document holds the list.

Executed 2026-12-03 at `b0a8e888c`, one run per root, `--json`:

| root | holding captures | satisfy | under-record | no record | unreadable |
|---|---|---|---|---|---|
| `docs/development/phase-2/evidence` | 9 | 0 | 0 | **9** | 0 |
| `docs/development/phase-3/evidence` | 11 | 0 | 0 | **11** | 0 |
| `docs/development/phase-4/evidence` | 1 | 0 | 0 | **1** | 0 |
| `docs/development/phase-5/evidence` | 3 | 0 | 0 | **3** | 0 |
| `docs/development/phase-6/evidence` | 5 | 0 | 0 | **5** | 0 |

**Phase 02** — `f184`, `p2-03-1`, `p2-05-3`, `p2-05-4`, `p2-05-5`, `p2-05-6`, `p2-05-7`,
`p2-06-11`, `p2-06-12`

**Phase 03** — `gap104-site-content-2026-11-26`, `m1-storefront-baseline-2026-11-12`,
`m2b-stylique-2026-11-12`, `m2c-techzonix-2026-11-12`, `m2e-all-stores-2026-11-12`,
`m7-platform-2026-11-15`, `p03-a03-product-checkout-shots-2026-12-01`,
`p03-a03-themes-product-checkout-2026-12-01`, `p03-b02-theme-editor-shell`,
`storefront-baseline-2026-11-12`, `storefront-baseline-2026-11-12b`

**Phase 04** — `journey-2026-12-01`

**Phase 05** — `p05-16-four-combinations-2026-11-26`, `p5-11-stat-hint-2026-11-17`,
`p5-r8-four-combinations-2026-11-24`

**Phase 06** — `d25-p0516-shared-chrome-2026-11-30`, `gap-179-superadmin-ux`,
`gap-179-superadmin-ux-slice-2`, `gap-179-superadmin-ux-slice-3`, `nav-004-operator-navigation`

**THE COUNT MOVED BY ONE IN TWO DAYS, WHICH IS THE ARGUMENT FOR THE NAMES AND AGAINST THE NUMBER.**
The row's 2026-12-01 measurement records phase-3 at **10** and the non-2.5 population at **28**;
measured today it is **11** and **29**. The added directory is one of the two
`p03-a03-…-2026-12-01` pairs, both first committed on 2026-12-01 — so the figure went stale inside
the same day it was taken, by ordinary work on another branch. Any count of this population is
therefore a measurement with a date on it and not a property of the project, and this document gives
the date, the commit and the command for each.

---

## 6. The status label: unchanged, and why that is not a dodge

The row asks *"whether `PARTIALLY IMPLEMENTED` is the right label for a requirement that 9 of 94
directories satisfy"*. **The answer is that the label and the disposition answer different
questions, and only one of them is this document's.**

- The **disposition** is about what is OWED. Nothing is: §1 and §2.
- The **label** is about what was MEASURED. The requirement is satisfied for 9 directories and not
  for 114. A `VERIFIED COMPLETE` token would tell every reader of the `Totals` summary that this
  requirement is met, which is not what the census says. That is the silent-closure shape this
  project has been bitten by, and it would be introduced by the document whose purpose is to make
  the remainder visible.

So the label **stays `PARTIALLY IMPLEMENTED`**, and the partial is now qualified in the row as
**permanent and enumerated** rather than residual — which is the substantive change, because a
`PARTIALLY IMPLEMENTED` row with an open `Next action` dispatches work and this one must not.

**And the promotion is not this lane's in any case.** `P2.5-F-04` settles the precedent in its own
closing line: *"whether it moves is a promotion decision, which is not engineering's"* — and that
row was promoted by the integrator, not by the lane that produced its evidence. Moving this label
would additionally change four derived summary figures that `MasterPlanTraceabilityCountsTest`
asserts, which is a reconciliation to be made with that suite runnable; it was not runnable here
(§7).

---

## 7. What was executed, and what could not be — stated precisely

**Executed, 2026-12-03 at `b0a8e888c` on `claude/w9-l5-evid`:**

1. `php tests/Support/bin/census-evidence-record-completeness.php` — figures in §3.
2. The same census with `--json --root` for each of the five other phase roots — figures in §5.
3. The ratchet's three assertions computed directly from its own `UNDER_RECORDING` and `NO_RECORD`
   constants against the census JSON — the four empty diffs in §4.

**EXECUTED LATER THE SAME DAY, once a working dependency tree became available — so the limitation
this section first recorded is DISCHARGED rather than standing.** The container had no `vendor/` and
no PHPUnit at all while the disposition was written; a `--prefer-source` install in a sibling
directory then completed and was hardlinked into this worktree (`cp -al`, **not** a symlink:
composer's `autoload_psr4.php` derives `$baseDir` from `__DIR__`, so a symlink would have loaded
`App\` and `Tests\` from the other tree — verified after linking that `App\` resolves to
`/home/user/wt/l5-evid/app`).

```
$ php artisan test --filter=EvidenceDirectoriesRecordWhatTheyVouchForTest
  ✓ premise the census still reads the evidence base
  ✓ no new directory under records or lacks a record
  ✓ every declared directory still has the defect it was declared for
  Tests:    3 passed (14 assertions)          exit 0

$ python3 tests/Support/bin/mutate-p25-f03-g03-ratchets.py
  11 mutants, ALL CAUGHT                      exit 0
```

Both of this requirement's mutants are among them and both are caught: *"A DIRECTORY THAT HAS A
RECORD IS DECLARED AS HAVING NONE (a stale exemption)"* and *"a declared under-recorder is dropped
from the list while still under-recording"* — which is the pair that makes the enumerated exemption
load-bearing rather than decorative, and the reason §4 points at the test instead of copying its
list. The census's own two mutants are caught as well (*"THE CENSUS READS NOTHING"*, *"THE ARABIC
CENSUS READS COMMENTS AGAIN"*), so the instrument behind §3's figures is not vacuous either. Sources
were restored: `git status --short` is empty after the run.

**RE-VERIFIED ON AN INDEPENDENT TREE, 2026-12-03.** The run above was taken against a `vendor/`
that was a **hardlink** tree sharing inodes with another checkout; hardlinks are real directory
entries so it was valid, but it was re-proved rather than assumed once a genuinely independent copy
existed. Measured first: `links=1`, distinct inode, **0** shared files under `vendor/` on a full
scan, **0** `.git` directories, `App\` resolving to this worktree. Both commands reproduced
**identically** — 3 passed / 14 assertions, 11 of 11 mutants caught, 0 survived, sources restored,
`git status --short` empty. **Nothing moved**, so no figure in §3 or §5 was an artefact of the shared
tree.

**ONE FIGURE DRIFTED AND IS RECORDED AS MEASURED RATHER THAN QUOTED:** the row says the harness has
**10** mutants; today it runs **11**. Nothing asserts that number, which is why it moved — the same
hazard this document avoids for the 85, which is why the claim to carry forward is *"every mutant is
caught"* and not a count.

## 8. The residual this disposition leaves, named rather than absorbed

**Going forward is enforced for `phase-2.5/evidence` only.** The 29 directories in §5 are exempted
historically on the same permanent grounds, but **no ratchet stops the 30th** from being added
without a record, because the census's default root is deliberately unchanged and this document does
not write a second ratchet. That is a real gap in "satisfied going forward" taken repository-wide,
it is **not** closed here, and it belongs to whoever owns those phases' evidence rather than to
Phase 2.5 — the dispatch for this item says the ratchet already exists and is not to be duplicated.
The cheapest honest closure is one assertion over the other five roots with its own declared list,
which is engineering and needs no owner decision; it is recorded here so that it is a named residual
instead of a silent one.

---

**2026-12-13 — THIS RESIDUAL IS CLOSED, AND CLOSING IT FOUND A TREE §5 NEVER LOOKED AT.** The
paragraph above stands as written on 2026-12-03; this note records what has happened since, rather
than editing a dated measurement. The "cheapest honest closure" it proposes — one assertion over the
other five roots with its own declared list — was built on 2026-12-09 as
`tests/Unit/Ui/EvidenceRecordsAcrossPhasesTest`, which declares the record-less set of the
`phase-2`…`phase-6` trees and asserts it in both directions, so the 30th cannot join quietly.

**But the root set those two ratchets cover is itself hand-maintained, and nothing was guarding it.**
Asked of every evidence tree the repository tracks (`git ls-files`, so the question cannot go stale
as directories are added) there are **ten** trees, the two ratchets covered **six**, and of the other
four `docs/design-system/evidence` holds **14** capture-bearing directories with **no**
`measurements.json` — a population this document's §5 did not enumerate, because §5's subject was
the phase trees, and which no test declared. The remaining three hold **zero** capture-bearing
directories (`docs/development/evidence`, `docs/development/phase-1/evidence`, and the
repository-root `evidence/`: Markdown write-ups, MySQL roster reports and logs, harness HTML/JSON),
so they satisfy the requirement vacuously.

`tests/Unit/Ui/EveryEvidenceTreeIsRatchetedTest` closes the class rather than the instance: the root
set is **discovered** instead of listed, so a new evidence tree is a red test naming itself; the 14
are grandfathered **by name** in both directions; the three capture-free trees are **declared** so a
vacuous pass cannot stop being vacuous in silence; and the sentence "the Phase-2.5 tree is ratcheted"
is pinned where it actually rests — the census's **default root**, one assignment in a shell script
that nothing checked, proved by comparing the default run against an explicit one.

**The disposition of the 14 is this document's, by the same reasoning and with nothing new added to
it:** their renders are gone, so their records cannot be produced after the fact, and they join the
**enumerated historical exemption** rather than being "fixed" by a re-run that would describe
different pages. One of them, `typography-2026-11-04`, carries `before-matrix.json` and
`after-matrix.json` — a machine-readable record under a different NAME, the same distinction §5 drew
for the ten phase directories holding some other `.json`, and the same conclusion: a fact for the
reader, not a reason to change what the requirement asks for.

**Executed 2026-12-13:** `EveryEvidenceTreeIsRatchetedTest` 6 passed / 28 assertions; both sibling
ratchets re-run at the same head, 8 passed / 68 assertions;
`tests/Support/bin/mutate-p25-g03-evidence-tree-coverage.py` 10 mutants, **all caught**, exit 0 —
the first mutation roster `EvidenceRecordsAcrossPhasesTest` has ever had, so three of its claims had
never been inverted. Registered in `UiMutationRostersAreLiveTest` so the roster cannot go dead.
**Nothing was weakened:** no historical `measurements.json` was written or overwritten, no evidence
was deleted, neither sibling ratchet's declared subject was widened, and the requirement is still not
recorded as waived.
